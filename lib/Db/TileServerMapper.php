<?php

declare(strict_types=1);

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

/**
 * @extends QBMapper<TileServer>
 */
class TileServerMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'phonetrack_tile_srvrs', TileServer::class);
	}

	/**
	 * @param int $id
	 * @return TileServer
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function getTileServer(int $id): TileServer {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			);

		/** @var TileServer $tileServer */
		$tileServer = $this->findEntity($qb);
		return $tileServer;
	}

	/**
	 * @param int $id
	 * @param string|null $userId
	 * @return TileServer
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function getTileServerOfUser(int $id, ?string $userId): TileServer {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			);
		if ($userId === null) {
			$qb->andWhere(
				$qb->expr()->isNull('user_id')
			);
		} else {
			$qb->andWhere(
				$qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);
		}

		/** @var TileServer $tileServer */
		$tileServer = $this->findEntity($qb);
		return $tileServer;
	}

	/**
	 * Tile server attributions are rendered as HTML by the map libraries.
	 * The value is rebuilt from scratch: the text is escaped, only a small
	 * set of harmless inline tags is kept and those tags are emitted without
	 * their attributes, except an http(s) href on anchors. strip_tags() keeps
	 * every attribute of the tags it allows, so filtering the result is not
	 * enough, an event handler on any allowed tag would survive.
	 */
	public static function sanitizeAttribution(?string $html): ?string {
		if ($html === null || $html === '') {
			return $html;
		}
		$stripped = strip_tags($html, '<a><br><b><strong><em><i>');
		$result = '';
		$offset = 0;
		if (preg_match_all('/<(\/?)(a|br|b|strong|em|i)(?=[\s\/>])[^>]*>/i', $stripped, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
			foreach ($matches as $match) {
				$result .= self::escapeAttributionText(substr($stripped, $offset, $match[0][1] - $offset));
				$result .= self::buildAttributionTag($match[1][0] === '/', strtolower($match[2][0]), $match[0][0]);
				$offset = $match[0][1] + strlen($match[0][0]);
			}
		}
		return $result . self::escapeAttributionText(substr($stripped, $offset));
	}

	private static function escapeAttributionText(string $text): string {
		// attributions commonly use entities such as &copy;, keep the valid ones
		return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
	}

	private static function buildAttributionTag(bool $isClosingTag, string $tag, string $source): string {
		if ($isClosingTag) {
			return '</' . $tag . '>';
		}
		if ($tag === 'a' && preg_match('/href\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $source, $m) === 1) {
			$url = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
			if (preg_match('/^https?:\/\//i', $url) === 1) {
				return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">';
			}
		}
		return '<' . $tag . '>';
	}

	/**
	 * @param string|null $userId
	 * @return TileServer[]
	 * @throws Exception
	 */
	public function getTileServersOfUser(?string $userId): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName());
		if ($userId === null) {
			$qb->where(
				$qb->expr()->isNull('user_id')
			);
		} else {
			$qb->where(
				$qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);
		}

		$tileServers = $this->findEntities($qb);
		// stored values may predate the sanitization
		foreach ($tileServers as $tileServer) {
			$tileServer->setAttribution(self::sanitizeAttribution($tileServer->getAttribution()));
		}
		return $tileServers;
	}

	/**
	 * @param string $userId
	 * @return int
	 * @throws Exception
	 */
	public function deleteTileServersOfUser(string $userId): int {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);
		return $qb->executeStatement();
	}

	/**
	 * @param int $id
	 * @param string|null $userId
	 * @return int
	 * @throws Exception
	 */
	public function deleteTileserver(int $id, ?string $userId): int {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			);
		if ($userId === null) {
			$qb->andWhere(
				$qb->expr()->isNull('user_id')
			);
		} else {
			$qb->andWhere(
				$qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);
		}
		return $qb->executeStatement();
	}

	/**
	 * @param string|null $userId
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $minZoom
	 * @param int|null $maxZoom
	 * @return TileServer
	 * @throws Exception
	 */
	public function createTileServer(?string $userId, int $type, string $name, string $url, ?string $attribution,
		?int $minZoom = null, ?int $maxZoom = null): TileServer {
		$tileServer = new TileServer();
		$tileServer->setUserId($userId);
		$tileServer->setType($type);
		$tileServer->setName($name);
		$tileServer->setUrl($url);
		$tileServer->setAttribution(self::sanitizeAttribution($attribution));
		$tileServer->setMinZoom($minZoom);
		$tileServer->setMaxZoom($maxZoom);
		/** @var TileServer $createdTileServer */
		$createdTileServer = $this->insert($tileServer);
		return $createdTileServer;
	}

	/**
	 * @param int $id
	 * @param string|null $userId
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $minZoom
	 * @param int|null $maxZoom
	 * @return TileServer
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function updateTileServer(
		int $id, ?string $userId, int $type,
		string $name, string $url, ?string $attribution,
		?int $minZoom, ?int $maxZoom,
	): TileServer {
		$tileServer = $this->getTileServerOfUser($id, $userId);
		$tileServer->setName($name);
		$tileServer->setUrl($url);
		$tileServer->setType($type);
		$tileServer->setAttribution(self::sanitizeAttribution($attribution));
		$tileServer->setMinZoom($minZoom);
		$tileServer->setMaxZoom($maxZoom);
		return $this->update($tileServer);
	}
}
