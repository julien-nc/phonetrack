<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Proxim>
 */
class ProximMapper extends QBMapper {

	/**
	 * Upper bound of proximity alerts per device, alert checks run on every
	 * logged point and webhooks are fetched by the server.
	 */
	public const MAX_PER_DEVICE = 100;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'phonetrack_proxims', Proxim::class);
	}

	public function find(int $id): Proxim {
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
	 * @return Proxim[]
	 * @throws Exception
	 */
	public function findByDeviceId(int $deviceId): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('deviceid1', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			)
			->orWhere(
				$qb->expr()->eq('deviceid2', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntities($qb);
	}

	/**
	 * @param int $deviceId
	 * @return Proxim[]
	 * @throws Exception
	 */
	/**
	 * @param int $deviceId
	 * @return int
	 * @throws Exception
	 */
	public function countByDeviceId1(int $deviceId): int {
		$qb = $this->db->getQueryBuilder();

		$qb->selectAlias($qb->createFunction('COUNT(*)'), 'count')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('deviceid1', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			);

		return (int)$qb->executeQuery()->fetchOne();
	}

	public function findByDeviceId1(int $deviceId): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('deviceid1', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntities($qb);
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
				$qb->expr()->orX(
					$qb->expr()->eq('deviceid1', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)),
					$qb->expr()->eq('deviceid2', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
				)
			);

		$nbDeleted = $qb->executeStatement();
		return $nbDeleted;
	}
}
