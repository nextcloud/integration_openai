<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Migration;

use Closure;
use OCA\OpenAi\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Converts the user config rows of the app to the IUserConfig format.
 *
 * All values become lazy loaded: every key of this app is only read when a
 * user runs a task or opens the settings, so none of them is needed during
 * the boot of the cloud. Lazy loading is also what lets IUserConfig reads
 * reach the rows at all: a value stored as non-lazy is invisible to a lazy
 * lookup unless the fast cache happens to be loaded.
 *
 * The values themselves are rewritten unchanged. The per-service user
 * credentials stay encrypted with ICrypto by the app, as before.
 */
class Version060002Date20261215160423 extends SimpleMigrationStep {
	public function __construct(
		private IUserConfig $userConfig,
		private IDBConnection $db,
	) {
	}

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('userid', 'configkey', 'configvalue')
			->from('preferences')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID, IQueryBuilder::PARAM_STR)));
		$result = $qb->executeQuery();

		// storage failures must abort the migration: a marked-as-executed
		// failure would leave the legacy rows forever unreadable, while a
		// re-run rewrites every row idempotently
		while ($row = $result->fetch()) {
			$this->userConfig->setValueString(
				(string)$row['userid'], Application::APP_ID, (string)$row['configkey'],
				(string)$row['configvalue'], lazy: true,
			);
		}
		$result->closeCursor();
	}
}
