<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Repair the session links in the shares, public shares and devices tables.
 *
 * In some upgrade scenarios, the data copy performed in
 * Version010000Date20251207150008, Version010000Date20251207164052 and
 * Version010000Date20251207171022 was skipped (e.g. when the old sessionid
 * column had already been dropped by the time the copy ran, or when the
 * schema and the migration bookkeeping were out of sync). This left rows
 * with the default session_token ('initial') and session_id (0), so shares,
 * public shares and devices could no longer be linked to their session.
 */
class Version010801Date20261205144907 extends SimpleMigrationStep {

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 */
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options) {
	}

	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options) {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$schemaChanged = false;

		foreach (['phonetrack_shares', 'phonetrack_pubshares', 'phonetrack_devices'] as $tableName) {
			if (!$schema->hasTable($tableName)) {
				$output->warning('Missing table: ' . $tableName);
				continue;
			}
			$table = $schema->getTable($tableName);
			if (!$table->hasColumn('session_id')) {
				$table->addColumn('session_id', Types::BIGINT, [
					'notnull' => true,
					'default' => 0,
					'unsigned' => true,
				]);
				$schemaChanged = true;
			}
			if (!$table->hasColumn('session_token')) {
				$table->addColumn('session_token', Types::STRING, [
					'notnull' => true,
					'default' => 'initial',
					'length' => 300,
				]);
				$schemaChanged = true;
			}
		}

		return $schemaChanged ? $schema : null;
	}

	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options) {
		$schema = $schemaClosure();
		foreach (['phonetrack_shares', 'phonetrack_pubshares', 'phonetrack_devices'] as $tableName) {
			if (!$schema->hasTable($tableName)) {
				$output->warning('Missing table: ' . $tableName);
				continue;
			}
			$table = $schema->getTable($tableName);
			if (!$table->hasColumn('session_id') || !$table->hasColumn('session_token')) {
				$output->warning('Missing session columns in table: ' . $table->getName());
				continue;
			}

			$oldSessionIdAvailable = $table->hasColumn('sessionid');

			if ($oldSessionIdAvailable) {
				// set session_token <- sessionid for rows that were never filled
				$qbUpdateNewCol = $this->db->getQueryBuilder();
				$qbUpdateNewCol->update($tableName)
					->set('session_token', 'sessionid')
					->where($qbUpdateNewCol->expr()->eq('session_token', $qbUpdateNewCol->createNamedParameter('initial', IQueryBuilder::PARAM_STR)));
				$qbUpdateNewCol->executeStatement();
			}

			$this->fillSessionIds($tableName, $output);

			$unlinked = $this->countUnlinkedRows($tableName);
			if ($unlinked > 0) {
				$reason = $oldSessionIdAvailable
					? 'their session does not exist anymore'
					: 'the legacy sessionid column is missing so their session link cannot be restored';
				$output->warning($unlinked . ' row(s) in ' . $tableName . ' are not linked to a session: ' . $reason);
			}
		}
	}

	private function countUnlinkedRows(string $tableName): int {
		$qbCount = $this->db->getQueryBuilder();
		$qbCount->select($qbCount->func()->count('id'))
			->from($tableName)
			->where($qbCount->expr()->eq('session_id', $qbCount->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $qbCount->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	private function fillSessionIds(string $tableName, IOutput $output): void {
		// set the session_id for all rows that do not have one yet
		$qbUpdate = $this->db->getQueryBuilder();
		$qbUpdate->update($tableName)
			->set('session_id', $qbUpdate->createParameter('session_id_param'))
			->where(
				$qbUpdate->expr()->eq('id', $qbUpdate->createParameter('row_id_param')),
				$qbUpdate->expr()->eq('session_id', $qbUpdate->createParameter('zero_param'))
			);

		$qbSelectSession = $this->db->getQueryBuilder();
		$qbSelectSession->select('id')
			->from('phonetrack_sessions')
			->where(
				$qbSelectSession->expr()->eq('token', $qbSelectSession->createParameter('session_token_param'))
			);

		$sessionTokenToId = [];

		$qbSelectRows = $this->db->getQueryBuilder();
		$qbSelectRows->select('id', 'session_token')
			->from($tableName);
		$rowsResult = $qbSelectRows->executeQuery();
		$repairedCount = 0;
		while ($row = $rowsResult->fetch()) {
			$rowId = $row['id'];
			$sessionToken = $row['session_token'];
			$sessionId = null;
			if (isset($sessionTokenToId[$sessionToken])) {
				$sessionId = $sessionTokenToId[$sessionToken];
			} else {
				$qbSelectSession->setParameter('session_token_param', $sessionToken, IQueryBuilder::PARAM_STR);
				$req = $qbSelectSession->executeQuery();
				while ($srow = $req->fetch()) {
					$sessionId = $srow['id'];
					$sessionTokenToId[$sessionToken] = $sessionId;
				}
			}
			if ($sessionId !== null) {
				$qbUpdate->setParameter('session_id_param', $sessionId, IQueryBuilder::PARAM_INT);
				$qbUpdate->setParameter('row_id_param', $rowId, IQueryBuilder::PARAM_INT);
				$qbUpdate->setParameter('zero_param', 0, IQueryBuilder::PARAM_INT);
				$repairedCount += $qbUpdate->executeStatement();
			}
		}
		$rowsResult->closeCursor();
		if ($repairedCount > 0) {
			$output->info('Repaired the session link of ' . $repairedCount . ' row(s) in ' . $tableName);
		}
	}
}
