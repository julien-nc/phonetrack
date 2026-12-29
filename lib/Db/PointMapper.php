<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PDO;

/**
 * @extends QBMapper<Point>
 */
class PointMapper extends QBMapper {

	/**
	 * Upper bound of any point query, the value comes from request
	 * parameters on public endpoints and must not be unbounded.
	 */
	public const MAX_QUERY_RESULTS = 10000;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'phonetrack_points', Point::class);
	}

	/**
	 * @param $id
	 * @return Point
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function find($id): Point {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntity($qb);
	}

	/**
	 * @param int $deviceId
	 * @param int $pointId
	 * @return Point
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function getDevicePoint(int $deviceId, int $pointId): Point {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('deviceid', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			)
			->andWhere(
				$qb->expr()->eq('id', $qb->createNamedParameter($pointId, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntity($qb);
	}

	/**
	 * @param int $deviceId
	 * @return Point
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function getLastDevicePoint(int $deviceId): Point {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('deviceid', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			)
			->orderBy('timestamp', 'DESC')
			->setMaxResults(1);

		return $this->findEntity($qb);
	}

	/**
	 * @param int $deviceId
	 * @param int|null $minTimestamp
	 * @param int|null $maxTimestamp
	 * @param int $maxPoints
	 * @param int|null $minSatellites
	 * @param int|null $maxSatellites
	 * @param int|null $minAltitude
	 * @param int|null $maxAltitude
	 * @param int|null $minAccuracy
	 * @param int|null $maxAccuracy
	 * @param int|null $minBatteryLevel
	 * @param int|null $maxBatteryLevel
	 * @param int|null $minSpeed
	 * @param int|null $maxSpeed
	 * @param int|null $minBearing
	 * @param int|null $maxBearing
	 * @return array
	 * @throws Exception
	 */
	public function getDevicePoints(
		int $deviceId, ?int $minTimestamp = null, ?int $maxTimestamp = null, int $maxPoints = 1000,
		?int $minSatellites = null, ?int $maxSatellites = null,
		?int $minAltitude = null, ?int $maxAltitude = null,
		?int $minAccuracy = null, ?int $maxAccuracy = null,
		?int $minBatteryLevel = null, ?int $maxBatteryLevel = null,
		?int $minSpeed = null, ?int $maxSpeed = null,
		?int $minBearing = null, ?int $maxBearing = null,
	): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('deviceid', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			);
		if ($minTimestamp !== null) {
			$qb->andWhere(
				$qb->expr()->gt('timestamp', $qb->createNamedParameter($minTimestamp, IQueryBuilder::PARAM_INT))
			);
		}
		if ($maxTimestamp !== null) {
			$qb->andWhere(
				$qb->expr()->lt('timestamp', $qb->createNamedParameter($maxTimestamp, IQueryBuilder::PARAM_INT))
			);
		}
		if ($minSatellites !== null || $maxSatellites !== null) {
			$qb->andWhere(
				$qb->expr()->isNotNull('satellites')
			);
		}
		if ($minSatellites !== null) {
			$qb->andWhere(
				$qb->expr()->gt('satellites', $qb->createNamedParameter($minSatellites, IQueryBuilder::PARAM_INT))
			);
		}
		if ($maxSatellites !== null) {
			$qb->andWhere(
				$qb->expr()->lt('satellites', $qb->createNamedParameter($maxSatellites, IQueryBuilder::PARAM_INT))
			);
		}
		$floatColumns = [
			'accuracy' => ['min' => $minAccuracy, 'max' => $maxAccuracy],
			'altitude' => ['min' => $minAltitude, 'max' => $maxAltitude],
			'speed' => ['min' => $minSpeed, 'max' => $maxSpeed],
			'bearing' => ['min' => $minBearing, 'max' => $maxBearing],
			'batterylevel' => ['min' => $minBatteryLevel, 'max' => $maxBatteryLevel],
		];
		foreach ($floatColumns as $column => $values) {
			if ($values['min'] !== null || $values['max'] !== null) {
				$qb->andWhere(
					$qb->expr()->isNotNull($column)
				);
			}
			if ($values['min'] !== null) {
				$qb->andWhere(
					$qb->expr()->gt($column, $qb->createNamedParameter($values['min'], IQueryBuilder::PARAM_STR))
				);
			}
			if ($values['max'] !== null) {
				$qb->andWhere(
					$qb->expr()->lt($column, $qb->createNamedParameter($values['max'], IQueryBuilder::PARAM_STR))
				);
			}
		}
		// sort order is DESC to make sure we get the most recent points with the limit (maxPoints),
		// we reverse the order anyway
		$qb->orderBy('timestamp', 'DESC');
		// maxPoints can be 0 when the frontend setting is empty,
		// a limit of 0 would silently return no point at all
		$qb->setMaxResults(min(max(1, $maxPoints), self::MAX_QUERY_RESULTS));

		return array_reverse($this->findEntities($qb));
	}

	/**
	 * @param int $deviceId
	 * @return int
	 * @throws Exception
	 */
	public function deleteByDeviceId(int $deviceId): int {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('deviceid', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			);

		$nbDeleted = $qb->executeStatement();
		return $nbDeleted;
	}

	/**
	 * @param int $deviceId
	 * @param float $lat
	 * @param float $lon
	 * @param int $timestamp
	 * @param float|null $accuracy
	 * @param float|null $altitude
	 * @param float|null $batterylevel
	 * @param int|null $satellites
	 * @param string $useragent
	 * @param float|null $speed
	 * @param float|null $bearing
	 * @return Point
	 * @throws Exception
	 */
	public function addPoint(
		int $deviceId, float $lat, float $lon, int $timestamp,
		?float $accuracy = null, ?float $altitude = null, ?float $batterylevel = null, ?int $satellites = null,
		string $useragent = '', ?float $speed = null, ?float $bearing = null,
	): Point {
		$point = new Point();
		$point->setDeviceid($deviceId);
		$point->setLat($lat);
		$point->setLon($lon);
		$point->setTimestamp($timestamp);
		$point->setUseragent('');
		$point->setAccuracy($accuracy);
		$point->setAltitude($altitude);
		$point->setBatterylevel($batterylevel);
		$point->setSatellites($satellites);
		$point->setUseragent($useragent);
		$point->setSpeed($speed);
		$point->setBearing($bearing);
		return $this->insert($point);
	}

	public function countPointsPerUser(string $userId): int {
		$qb = $this->db->getQueryBuilder();

		/*
		equivalent of
		SELECT count(*) as co
			FROM *PREFIX*phonetrack_points AS p
			INNER JOIN *PREFIX*phonetrack_devices AS d ON p.deviceid=d.id
			INNER JOIN *PREFIX*phonetrack_sessions AS s ON d.session_token=s.token
			WHERE s.' . $this->dbdblquotes . 'user' . $this->dbdblquotes . '=' . $this->db_quote_escape_string($userid) . ' ;
		*/

		$qb->selectAlias($qb->createFunction('COUNT(*)'), 'count_points')
			->from($this->getTableName(), 'point')
			->innerJoin('point', 'phonetrack_devices', 'device', $qb->expr()->eq('device.id', 'point.deviceid'))
			->innerJoin('point', 'phonetrack_sessions', 'session', $qb->expr()->eq('device.session_id', 'session.id'))
			->where(
				$qb->expr()->eq('session.user', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);

		$res = $qb->executeQuery();
		return (int)$res->fetchOne();
	}

	/**
	 * @param int $deviceId
	 * @param int $number
	 * @param string $dbType
	 * @return int
	 * @throws Exception
	 */
	public function deleteFirstPointsOfDevice(int $deviceId, int $number, string $dbType): int {
		if ($dbType === 'pgsql') {
			$deletionQuery = '
				DELETE FROM *PREFIX*phonetrack_points
				WHERE id IN (
					SELECT id
					FROM *PREFIX*phonetrack_points
					WHERE deviceid = ?
					ORDER BY timestamp ASC LIMIT ' . $number . '
				);
			';
			$deletionStatement = $this->db->prepare($deletionQuery);
			$res = $deletionStatement->execute([$deviceId]);
			return $res->rowCount();
			// I can't get this to work
			/*
			$qbSelectPointIds = $this->db->getQueryBuilder();
			$qbSelectPointIds->select('id')
				->from($this->getTableName(), 'p222')
				->where(
					$qbSelectPointIds->expr()->eq(
						'p222.deviceid',
						$qbSelectPointIds->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT),
						IQueryBuilder::PARAM_INT,
					)
				)
				->orderBy('timestamp', 'ASC')
				->setMaxResults($number);

			$qbDelete = $this->db->getQueryBuilder();
			$qbDelete->delete($this->getTableName(), 'p111')
				->where(
					$qbDelete->expr()->in(
						'p111.id',
						$qbDelete->createFunction($qbSelectPointIds->getSQL()),
						IQueryBuilder::PARAM_INT_ARRAY,
					)
				);
			return $qbDelete->executeStatement();
			*/
		}

		// db type is not postgres
		$deletionQuery = 'DELETE FROM *PREFIX*phonetrack_points
			WHERE deviceid = ?
			ORDER BY timestamp ASC LIMIT ' . $number . ' ;';

		$deletionStatement = $this->db->prepare($deletionQuery);
		$res = $deletionStatement->execute([$deviceId]);
		return $res->rowCount();
		// this does not work, the qb does not add the order by and limit
		/*
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('deviceid', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			)
			->orderBy('timestamp', 'ASC')
			->setMaxResults($number);
		return $qb->executeStatement();
		*/
	}

	/**
	 * @param string $userId
	 * @param int $number
	 * @param string $dbType
	 * @return int
	 * @throws Exception
	 * @throws \Doctrine\DBAL\Exception
	 */
	public function deleteFirstPointsOfUser(string $userId, int $number, string $dbType): int {
		if ($dbType === 'mysql') {
			$sqlSelect = '
				SELECT p.id AS id
				FROM *PREFIX*phonetrack_points AS p
				INNER JOIN *PREFIX*phonetrack_devices AS d ON p.deviceid = d.id
				INNER JOIN *PREFIX*phonetrack_sessions AS s ON d.session_token = s.token
				WHERE s.user = ?
				ORDER BY timestamp ASC LIMIT ' . $number . ' ;';
			$req = $this->db->prepare($sqlSelect);
			$res = $req->execute([$userId]);
			// since 33
			// $pids = $res->fetchFirstColumn();
			$pids = $res->fetchAll(PDO::FETCH_COLUMN);
			$res->closeCursor();

			$qbDelete = $this->db->getQueryBuilder();
			$qbDelete->delete($this->getTableName())
				->where(
					$qbDelete->expr()->eq('id', $qbDelete->createParameter('point_id_param'))
				);

			foreach ($pids as $pid) {
				$qbDelete->setParameter('point_id_param', $pid, IQueryBuilder::PARAM_INT);
				$qbDelete->executeStatement();
			}
			return count($pids);
		}

		// type is not MySQL
		$quote = $dbType === 'pgsql' ? '"' : '';
		$sqlSelect = '
			DELETE FROM *PREFIX*phonetrack_points
			WHERE *PREFIX*phonetrack_points.id IN
				(SELECT p.id
				FROM *PREFIX*phonetrack_points AS p
				INNER JOIN *PREFIX*phonetrack_devices AS d ON p.deviceid = d.id
				INNER JOIN *PREFIX*phonetrack_sessions AS s ON d.session_token = s.token
				WHERE s.' . $quote . 'user' . $quote . ' = ?
				ORDER BY timestamp ASC LIMIT ' . $number . ')
			 ;';
		$req = $this->db->prepare($sqlSelect);
		$res = $req->execute([$userId]);
		return $res->rowCount();
	}

	/**
	 * @param list<array> $points
	 * @return void
	 * @throws Exception
	 * @throws \Throwable
	 */
	public function storePoints(array $points): void {
		// this is the fastest way to insert multiple rows at once
		// faster than a transaction with individual entity inserts
		$flatPoints = array_map(function (array $point) {
			return '(' . implode(',', [
				$this->db->quote($point[0], IQueryBuilder::PARAM_INT),
				$this->db->quote($point[2]),
				$this->db->quote($point[3]),
				$this->db->quote($point[1], IQueryBuilder::PARAM_INT),
				$point[10] ? $this->db->quote($point[10]) : 'NULL',
				$point[6] ? $this->db->quote($point[6]) : 'NULL',
				$point[4] ? $this->db->quote($point[4]) : 'NULL',
				$point[9] ? $this->db->quote($point[9]) : 'NULL',
				$point[8] ? $this->db->quote($point[8]) : $this->db->quote(''),
				$point[5] ? $this->db->quote($point[5]) : 'NULL',
				$point[7] ? $this->db->quote($point[7]) : 'NULL',
			]) . ')';
		}, $points);
		$sql = 'INSERT INTO *PREFIX*phonetrack_points
				(deviceid, lat, lon, timestamp,
				 accuracy, satellites, altitude, batterylevel,
				 useragent, speed, bearing)
				VALUES ' . implode(',', $flatPoints) . ' ;';
		$req = $this->db->prepare($sql);
		$res = $req->execute();
		$res->closeCursor();
	}
}
