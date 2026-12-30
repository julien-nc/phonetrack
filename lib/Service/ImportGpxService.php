<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use DateTime;
use OCA\PhoneTrack\Db\Device;
use OCA\PhoneTrack\Db\DeviceMapper;
use OCA\PhoneTrack\Db\Point;
use OCA\PhoneTrack\Db\PointMapper;
use OCA\PhoneTrack\Db\Session;
use OCA\PhoneTrack\Exceptions\QuotaExceededException;
use OCP\Files\File;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use XMLParser;

class ImportGpxService {

	private Session $session;
	private int $trackIndex;
	private string $currentXmlTag;
	private int $pointIndex;
	private array $currentPointList;
	private array $currentPoint;
	private Device $currentDevice;
	private array $tagStack = [];

	public function __construct(
		private LoggerInterface $logger,
		private IDBConnection $db,
		private PointMapper $pointMapper,
		private DeviceMapper $deviceMapper,
		private QuotaService $quotaService,
	) {
	}

	/**
	 * @throws QuotaExceededException When the quota is reached and the session owner blocks new points
	 */
	public function importGpx(File $gpxFile, Session $session): void {
		$this->session = $session;
		$this->trackIndex = 1;
		$xmlParser = xml_parser_create();
		xml_set_element_handler($xmlParser, [$this, 'gpxStartElement'], [$this, 'gpxEndElement']);
		xml_set_character_data_handler($xmlParser, [$this, 'gpxDataElement']);

		$fileDescriptor = $gpxFile->fopen('r');

		try {
			while ($data = fread($fileDescriptor, 4096000)) {
				//$this->logger->info('MEM USAGE '.memory_get_usage(), ['app' => $this->appName]);
				if (!xml_parse($xmlParser, $data, feof($fileDescriptor))) {
					$this->logger->error(
						'Exception in ' . $gpxFile->getName() . ' parsing at line '
						. xml_get_current_line_number($xmlParser) . ' : '
						. xml_error_string(xml_get_error_code($xmlParser)),
					);
					throw new \Exception(
						'Error parsing ' . $gpxFile->getName() . ' at line '
						. xml_get_current_line_number($xmlParser) . ' : '
						. xml_error_string(xml_get_error_code($xmlParser))
					);
				}
			}
		} finally {
			// the handle holds a shared lock on the file, it has to be released on any failure
			fclose($fileDescriptor);
		}
		if ($this->trackIndex === 1) {
			throw new \Exception('no_device_to_import');
		}
	}

	public function gpxStartElement(XMLParser $parser, string $name, array $attrs): void {
		$this->currentXmlTag = $name;
		$this->tagStack[] = $name;
		if ($name === 'TRK') {
			$device = new Device();
			$device->setSessionId($this->session->getId());
			$device->setSessionToken($this->session->getToken());
			$device->setName('device ' . $this->trackIndex);
			$this->currentDevice = $this->deviceMapper->insert($device);
			$this->pointIndex = 1;
			$this->currentPointList = [];
		} elseif ($name === 'TRKPT') {
			$this->currentPoint = [
				$this->currentDevice->getId(),
				$this->pointIndex,
				null,
				null,
				null,
				null,
				null,
				null,
				null,
				null,
				null,
			];
			if (array_key_exists('LAT', $attrs)) {
				$this->currentPoint[2] = (float)$attrs['LAT'];
			}
			if (array_key_exists('LON', $attrs)) {
				$this->currentPoint[3] = (float)$attrs['LON'];
			}
		}
	}

	public function gpxEndElement(XMLParser $parser, string $name) {
		array_pop($this->tagStack);
		if ($name === 'TRK') {
			// log last track points
			if (count($this->currentPointList) > 0) {
				$this->storePoints();
			}
			$this->trackIndex++;
			unset($this->currentPointList);
		} elseif ($name === 'TRKPT') {
			// store track point
			$this->currentPointList[] = $this->currentPoint;
			// if we have enough points, we store them and clean the points array
			if (count($this->currentPointList) >= 1000) {
				$this->storePoints();
				unset($this->currentPointList);
				$this->currentPointList = [];
			}
			$this->pointIndex++;
		}
	}

	/**
	 * The imported points count against the point quota of the session owner
	 * like the points logged by a device.
	 *
	 * @throws QuotaExceededException When the quota is reached and the owner blocks new points
	 */
	private function storePoints(): void {
		$quotaClearance = $this->quotaService->checkQuota(
			$this->currentDevice->getId(), $this->session->getUser(), $this->currentDevice->getName(),
			$this->session->getName(), count($this->currentPointList),
		);
		if (!$quotaClearance) {
			throw new QuotaExceededException();
		}
		$this->pointMapper->storePoints($this->currentPointList);
	}

	public function gpxDataElement(XMLParser $parser, string $data): void {
		$textContent = trim($data);
		if (!empty($textContent)) {
			if ($this->currentXmlTag === 'ELE') {
				$this->currentPoint[4] = (float)$textContent;
			} elseif ($this->currentXmlTag === 'SPEED') {
				$this->currentPoint[5] = (float)$textContent;
			} elseif ($this->currentXmlTag === 'SAT') {
				$this->currentPoint[6] = (int)$textContent;
			} elseif ($this->currentXmlTag === 'COURSE') {
				$this->currentPoint[7] = (float)$textContent;
			} elseif ($this->currentXmlTag === 'USERAGENT') {
				$this->currentPoint[8] = $textContent;
			} elseif ($this->currentXmlTag === 'BATTERYLEVEL') {
				$this->currentPoint[9] = (float)$textContent;
			} elseif ($this->currentXmlTag === 'ACCURACY') {
				$this->currentPoint[10] = (float)$textContent;
			} elseif ($this->currentXmlTag === 'TIME' && $this->tagStack[count($this->tagStack) - 2] === 'TRKPT') {
				$time = new DateTime($textContent);
				$this->currentPoint[1] = $time->getTimestamp();
			} elseif ($this->currentXmlTag === 'NAME' && $this->tagStack[count($this->tagStack) - 2] === 'TRK') {
				$this->currentDevice->setName($textContent);
				$this->deviceMapper->update($this->currentDevice);
			}
		}
	}
}
