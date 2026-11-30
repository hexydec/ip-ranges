<?php
declare(strict_types=1);
namespace hexydec\ipaddresses;

class datacentres extends generate {

	public static array $unmapped = [];

	/**
	 * Maps a cloud provider region identifier to an ISO 3166-1 alpha-2 country code
	 *
	 * @param string $region The cloud provider region string (e.g. 'us-east-1', 'westeurope')
	 * @return ?string The two-letter country code, or null if the region is not recognised
	 */
	protected static function regionToCountry(string $region) : ?string {
		$map = regionMapping::get();
		$region = \strtolower(\trim($region));

		// exact match
		if (\array_key_exists($region, $map)) {
			return $map[$region];

		// strip trailing number for AWS/Oracle style (e.g. eu-north-1 → eu-north)
		} else {
			$stripped = \preg_replace('/-?\d+$/', '', $region);
			if (\array_key_exists($stripped, $map)) {
				return $map[$stripped];
			}
		}

		// record unmapped items
		if (!\in_array($region, self::$unmapped)) {
			self::$unmapped[] = $region;
		}
		return null;
	}

	/**
	 * Fetches and yields Microsoft Azure IP ranges with their region identifiers
	 *
	 * @param string $url The URL of the Azure IP ranges JSON file
	 * @param ?string $cache The directory to cache downloaded data, or null to skip caching
	 * @return \Generator Yields associative arrays with 'range' and 'region' keys
	 */
	protected function getAzure(string $name, string $url, ?string $cache = null) : \Generator {
		if (($file = $this->fetch($url, $cache)) !== false && ($json = \json_decode($file)) !== null) {

			// service tags duplicate prefixes across a region-specific tag and its region-less umbrella tag - flag which prefixes resolve a country so the region-less duplicate can be skipped without buffering the output rows themselves
			$map = [];
			$resolved = [];
			foreach ($json->values AS $item) {
				if (($region = $item->properties->region ?? '') !== '') {
					if (!isset($map[$region])) {
						$map[$region] = self::regionToCountry($region);
					}
					if ($map[$region] !== null) {
						foreach ($item->properties->addressPrefixes ?? [] AS $prefix) {
							$resolved[$prefix] = true;
						}
					}
				}
			}

			// stream the results, skipping the region-less duplicate of anything already resolved above
			foreach ($json->values AS $item) {
				$region = $item->properties->region ?? null;
				foreach ($item->properties->addressPrefixes ?? [] AS $prefix) {
					if ($region || !isset($resolved[$prefix])) {
						yield [
							'name' => $name,
							'range' => $prefix,
							'country' => $region ? $map[$region] : null
						];
					}
				}
			}
		}
	}

	/**
	 * Fetches and yields Linode/Akamai IP ranges from the geoip endpoint
	 *
	 * @param ?string $cache The directory to cache downloaded data, or null to skip caching
	 * @return \Generator Yields CIDR range strings
	 */
	protected function getLinode(?string $cache = null) : \Generator {
		if (($result = $this->fetch('https://geoip.linode.com/', $cache)) !== false) {
			foreach (\explode("\n", \trim($result)) AS $item) {
				if (!\str_starts_with($item, '#')) {
					$parts = \explode(',', $item);
					yield [
						'name' => 'Linode',
						'range' => $parts[0],
						'country' => \strtolower($parts[1])
					];
				}
			}
		}
	}

	/**
	 * Fetches and yields Oracle Cloud IP ranges with their region identifiers
	 *
	 * @param ?string $cache The directory to cache downloaded data, or null to skip caching
	 * @return \Generator Yields associative arrays with 'range' and 'region' keys
	 */
	protected function getOracle(?string $cache = null) : \Generator {
		if (($result = $this->fetch('https://docs.oracle.com/en-us/iaas/tools/public_ip_ranges.json', $cache)) !== false && ($json = \json_decode($result)) !== null) {
			foreach ($json->regions ?? [] AS $region) {
				foreach ($region->cidrs AS $item) {
					yield [
						'name' => 'Oracle',
						'range' => $item->cidr,
						'country' => $region->region ? self::regionToCountry($region->region) : null
					];
				}
			}
		}
	}

	/**
	 * Fetches ASN prefix data from ipverse and yields ranges belonging to the listed datacentre ASNs
	 *
	 * @param ?string $cache The directory to cache downloaded data, or null to skip caching
	 * @return \Generator Yields associative arrays with 'name' and 'range' keys
	 */
	protected function getAsns(?string $cache = null) : \Generator {
		self::status('Fetching ASN ranges');
		$src = 'https://github.com/ipverse/as-ip-blocks/archive/refs/heads/master.zip';
		if (($file = $this->fetch($src, $cache, false)) !== false) {

			// open zip file and inspect files
			$za = new \ZipArchive();
			if ($za->open($file, \ZipArchive::RDONLY) === true) {
				$asns = datacentreAsns::get();
				$count = $za->numFiles;
				$time = \time();
				for ($i = 0; $i < $count; $i++) {
					$current = \time();
					if ($current !== $time) {
						\set_time_limit(30);
						self::render($count, $i, ['Processing ASN data']);
						$time = $current;
					}
					// the ASN is the folder name, so unlisted files are skipped before decoding
					$filename = $za->getNameIndex($i);
					$asn = \intval(\basename(\dirname($filename)));
					if (!\str_ends_with($filename, '/aggregated.json')) {

					} elseif (!isset($asns[$asn])) {

					} elseif (($content = $za->getFromIndex($i)) === false) {

					} elseif (($json = \json_decode($content)) === null) {

					} else {
						foreach ($json->prefixes->ipv4 ?? [] AS $item) {
							yield [
								'name' => $asns[$asn],
								'range' => $item
							];
						}
						foreach ($json->prefixes->ipv6 ?? [] AS $item) {
							yield [
								'name' => $asns[$asn],
								'range' => $item
							];
						}
					}
				}
			}
		}
	}

	/**
	 * Compiles datacentre IP ranges from AWS, GCP, Azure, CloudFlare, Linode, Oracle, IBM, and ASN sources
	 *
	 * @param ?string $cache The directory to cache downloaded data, or null to skip caching
	 * @return \Generator Yields associative arrays with 'name', 'range', and 'country' keys
	 */
	public function compile(?string $cache = null) : \Generator {

		// AWS and GCP
		$map = [
			'Amazon AWS' => 'https://ip-ranges.amazonaws.com/ip-ranges.json',
			'Google Cloud Platform' => 'https://www.gstatic.com/ipranges/cloud.json'
		];
		foreach ($map AS $key => $url) {
			self::status('Fetching '.$key.' ranges');
			if (($result = $this->fetch($url, $cache)) !== false && ($json = \json_decode($result)) !== null) {
				foreach ($json->prefixes ?? [] AS $item) {
					$range = $item->ipv4Prefix ?? $item->ipv6Prefix ?? $item->ip_prefix ?? null;
					$region = $item->region ?? $item->scope ?? '';
					if ($range !== null) {
						yield [
							'name' => $key,
							'range' => $range,
							'country' => self::regionToCountry($region)
						];
					}
				}
				foreach (\array_merge($json->ipv6_prefixes ?? [], $json->ipv6Prefixes ?? []) AS $item) {
					$range = $item->ipv6_prefix ?? $item->ipv6Prefix ?? null;
					$region = $item->region ?? $item->scope ?? '';
					if ($range !== null) {
						yield [
							'name' => $key,
							'range' => $range,
							'country' => self::regionToCountry($region)
						];
					}
				}
			}
		}

		// Azure
		$map = [
			'Microsoft Azure Public' => 'https://raw.githubusercontent.com/maciejporebski/azure-ips/refs/heads/main/ServiceTags_Public_Latest.json'
		];
		foreach ($map AS $key => $url) {
			self::status('Fetching '.$key.' ranges');
			yield from $this->getAzure($key, $url, $cache);
		}

		// cloudflare
		$map = [
			'https://www.cloudflare.com/ips-v4/',
			'https://www.cloudflare.com/ips-v6/'
		];
		self::status('Fetching CloudFlare ranges');
		foreach ($map AS $item) {
			foreach ($this->getFromText($item, $cache) AS $value) {
				yield [
					'name' => 'CloudFlare',
					'range' => $value,
					'country' => null
				];
			}
		}

		// linode
		self::status('Fetching Linode ranges');
		yield from $this->getLinode($cache);

		// oracle
		self::status('Fetching Oracle ranges');
		yield from $this->getOracle($cache);

		// IBM
		self::status('Fetching IBM ranges');
		foreach ($this->getFromHtml('https://cloud.ibm.com/docs/security-groups?topic=security-groups-ibm-cloud-ip-ranges', $cache) AS $item) {
			yield [
				'name' => 'IBM',
				'range' => $item,
				'country' => null
			];
		}

		// get ranges from matching ASN's
		foreach ($this->getAsns($cache) AS $item) {
			$item['country'] = null;
			yield $item;
		}
	}
}