<?php

// Copyright (C) 2010-2026 Combodo SAS
//
//   This file is part of iTop.
//
//   iTop is free software; you can redistribute it and/or modify
//   it under the terms of the GNU Affero General Public License as published by
//   the Free Software Foundation, either version 3 of the License, or
//   (at your option) any later version.
//
//   iTop is distributed in the hope that it will be useful,
//   but WITHOUT ANY WARRANTY; without even the implied warranty of
//   MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
//   GNU Affero General Public License for more details.
//
//   You should have received a copy of the GNU Affero General Public License
//   along with iTop. If not, see <http://www.gnu.org/licenses/>

/**
 * One-time migration of the case logs from the legacy storage (a text column and an index column in the table of the host
 * class) to one CaseLogEntry record per entry.
 *
 * - Called by the setup after the database structure has been updated.
 * - The legacy columns are only read. They are not modified nor dropped, they stay in the table as a frozen copy.
 * - Safe to run again: a case log whose entries already exist is skipped, and a marker is stored once everything was migrated.
 * - Nothing is guessed: a log whose index does not describe its text is migrated as one single entry holding the whole text,
 *   flagged in the metadata of the entry and reported.
 * - Every migrated log is read back from the database and compared with what was read from the legacy columns.
 *   Any difference stops the migration with an exception (the legacy data is untouched).
 *
 * @since 3.2.4
 */
class CaseLogMigration {

	/** @var string Name of the DBProperty that tells the migration was completed. */
	public const PROPERTY_DONE = 'caselog_entries_migration';
	/** @var int Number of host objects read per query. */
	public const BATCH_SIZE = 200;

	/** @var array Counters and anomalies of the current run. */
	protected static $aReport = [];

	/**
	 * Runs the migration of all the case log attributes of the data model.
	 *
	 * @param bool $bDryRun When true, nothing is written: the logs are parsed and counted only.
	 * @param int $iBatchSize
	 *
	 * @return array Report: counters per class and attribute, list of anomalies.
	 * @throws \CoreException when a migrated log does not read back identically.
	 */
	public static function Run(bool $bDryRun = false, int $iBatchSize = self::BATCH_SIZE): array {
		static::$aReport = ['hosts' => 0, 'entries' => 0, 'skipped' => 0, 'unparsed' => [], 'unmapped_changes' => 0, 'mapped_changes' => 0, 'attributes' => []];

		if(!$bDryRun && DBProperty::GetProperty(static::PROPERTY_DONE, '') !== '') {
			static::Log('Case log entries already migrated, nothing to do.');

			return static::$aReport;
		}

		@set_time_limit(0);
		foreach(static::ListLegacyCaseLogs() as $aSpec) {
			static::MigrateAttribute($aSpec, $bDryRun, $iBatchSize);
		}

		if(!$bDryRun) {
			DBProperty::SetProperty(static::PROPERTY_DONE, '3.2.4', 'Case log entries migrated to records');
		}
		static::Log(sprintf('Case logs: %d objects, %d entries, %d objects skipped (entries already present), %d logs that could not be parsed, change history mapped %d / not mapped %d.', static::$aReport['hosts'], static::$aReport['entries'], static::$aReport['skipped'], count(static::$aReport['unparsed']), static::$aReport['mapped_changes'], static::$aReport['unmapped_changes']));
		foreach(static::$aReport['unparsed'] as $sUnparsed) {
			static::LogWarning("Case log migrated as a single entry (index does not describe the text): $sUnparsed");
		}

		return static::$aReport;
	}

	/**
	 * Lists the case log attributes that still have their legacy columns in the database.
	 *
	 * @return array List of specifications: class, attcode, table, text column, index column (or null), root table, final class column (or null).
	 */
	public static function ListLegacyCaseLogs(): array {
		$aSpecs = [];
		foreach(MetaModel::GetClasses() as $sClass) {
			foreach(MetaModel::GetAttributesList($sClass, ['AttributeCaseLog']) as $sAttCode) {
				// - Only the class that declares the attribute owns the columns.
				if(MetaModel::GetAttributeOrigin($sClass, $sAttCode) !== $sClass) {
					continue;
				}
				/** @var \AttributeCaseLog $oAttDef */
				$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
				$aColumns = array_keys($oAttDef->GetLegacySQLColumns());
				$sTable = MetaModel::DBGetTable($sClass, $sAttCode);
				if($sTable === '' || !CMDBSource::IsTable($sTable) || !CMDBSource::IsField($sTable, $aColumns[0])) {
					continue;
				}
				$sRootClass = MetaModel::GetRootClass($sClass);
				$sFinalField = MetaModel::IsLeafClass($sRootClass) ? '' : (string)MetaModel::DBGetClassField($sRootClass);
				$aSpecs[] = [
					'class' => $sClass,
					'attcode' => $sAttCode,
					'table' => $sTable,
					'text' => $aColumns[0],
					'index' => CMDBSource::IsField($sTable, $aColumns[1]) ? $aColumns[1] : null,
					'root_table' => MetaModel::DBGetTable($sRootClass),
					'final_field' => ($sFinalField === '') ? null : $sFinalField,
				];
			}
		}

		return $aSpecs;
	}

	/**
	 * @param array $aSpec See ListLegacyCaseLogs()
	 * @param bool $bDryRun
	 * @param int $iBatchSize
	 *
	 * @throws \CoreException
	 */
	protected static function MigrateAttribute(array $aSpec, bool $bDryRun, int $iBatchSize): void {
		$sKey = $aSpec['class'].'::'.$aSpec['attcode'];
		static::$aReport['attributes'][$sKey] = ['hosts' => 0, 'entries' => 0];
		static::Log("Migrating case log $sKey from table {$aSpec['table']}...");

		$iLastId = 0;
		do {
			$aRows = static::ReadLegacyRows($aSpec, $iLastId, $iBatchSize);
			if(count($aRows) === 0) {
				break;
			}
			$iLastId = (int)end($aRows)['host_id'];

			$aUserIds = static::FindExistingUsers($aRows);
			$aMigratedByClass = [];
			foreach($aRows as $aRow) {
				$sHostClass = $aRow['final_class'] ?? $aSpec['class'];
				$iHostId = (int)$aRow['host_id'];
				if(static::HasEntries($sHostClass, $iHostId, $aSpec['attcode'])) {
					static::$aReport['skipped']++;
					continue;
				}

				[$aEntries, $bParsed] = static::ParseRow((string)$aRow['log_text'], (string)($aRow['log_index'] ?? ''));
				if(!$bParsed) {
					static::$aReport['unparsed'][] = "$sHostClass::$iHostId / {$aSpec['attcode']}";
				}
				static::$aReport['hosts']++;
				static::$aReport['entries'] += count($aEntries);
				static::$aReport['attributes'][$sKey]['hosts']++;
				static::$aReport['attributes'][$sKey]['entries'] += count($aEntries);
				if($bDryRun) {
					continue;
				}

				$aIds = static::WriteHost($sHostClass, $iHostId, $aSpec['attcode'], $aEntries, $aUserIds);
				$aMigratedByClass[$sHostClass][$iHostId] = [$aEntries, $aIds];
			}

			foreach($aMigratedByClass as $sHostClass => $aHosts) {
				static::MapChangeHistory($sHostClass, $aSpec['attcode'], $aHosts);
			}
		}
		while(count($aRows) === $iBatchSize);
	}

	/**
	 * Reads a batch of case logs in the legacy columns (read only).
	 *
	 * @param array $aSpec
	 * @param int $iAfterId
	 * @param int $iLimit
	 *
	 * @return array Rows: host_id, log_text, log_index, final_class.
	 */
	protected static function ReadLegacyRows(array $aSpec, int $iAfterId, int $iLimit): array {
		$sSelect = "t.`id` AS `host_id`, t.`{$aSpec['text']}` AS `log_text`";
		$sSelect .= ($aSpec['index'] !== null) ? ", t.`{$aSpec['index']}` AS `log_index`" : ", '' AS `log_index`";
		$sFrom = "`{$aSpec['table']}` AS t";
		if($aSpec['final_field'] !== null) {
			$sSelect .= ", r.`{$aSpec['final_field']}` AS `final_class`";
			$sFrom .= " JOIN `{$aSpec['root_table']}` AS r ON r.`id` = t.`id`";
		}
		$sSQL = "SELECT $sSelect FROM $sFrom WHERE t.`id` > $iAfterId AND t.`{$aSpec['text']}` IS NOT NULL AND t.`{$aSpec['text']}` <> '' ORDER BY t.`id` LIMIT $iLimit";

		return CMDBSource::QueryToArray($sSQL, MYSQLI_ASSOC);
	}

	/**
	 * Converts the legacy value to entries.
	 *
	 * @param string $sLog
	 * @param string $sIndex Serialized index.
	 *
	 * @return array [entries (oldest first), true if the index described the text]
	 */
	public static function ParseRow(string $sLog, string $sIndex): array {
		$aIndex = [];
		if($sIndex !== '') {
			$aUnserialized = utils::Unserialize($sIndex, ['allowed_classes' => false], false);
			if(is_array($aUnserialized)) {
				$aIndex = $aUnserialized;
			}
			else {
				return [[static::MakeUnparsedEntry($sLog)], false];
			}
		}
		if(!ormCaseLogLegacyReader::IsConsistent($sLog, $aIndex)) {
			return [[static::MakeUnparsedEntry($sLog)], false];
		}

		return [ormCaseLogLegacyReader::Parse($sLog, $aIndex), true];
	}

	/**
	 * @param string $sLog
	 *
	 * @return array Entry holding the whole text, flagged.
	 */
	protected static function MakeUnparsedEntry(string $sLog): array {
		$aEntry = ormCaseLog::MakeEntry(null, '', 0, ormCaseLog::ENUM_FORMAT_TEXT, $sLog);
		$aEntry['extra'] = ['migration' => 'unparsed'];

		return $aEntry;
	}

	/**
	 * @param string $sHostClass
	 * @param int $iHostId
	 * @param string $sAttCode
	 *
	 * @return bool True when there is already an entry for this case log.
	 */
	protected static function HasEntries(string $sHostClass, int $iHostId, string $sAttCode): bool {
		$oSearch = new DBObjectSearch('CaseLogEntry');
		$oSearch->AddCondition('host_class', $sHostClass);
		$oSearch->AddCondition('host_id', $iHostId);
		$oSearch->AddCondition('attcode', $sAttCode);
		$oSearch->AllowAllData();

		return (new DBObjectSet($oSearch))->CountExceeds(0);
	}

	/**
	 * Finds which of the authors still exist (the legacy index does not tell if a user was deleted since).
	 *
	 * @param array $aRows
	 *
	 * @return array User id => true
	 */
	protected static function FindExistingUsers(array $aRows): array {
		$aWanted = [];
		foreach($aRows as $aRow) {
			$sIndex = (string)($aRow['log_index'] ?? '');
			if($sIndex === '') {
				continue;
			}
			$aIndex = utils::Unserialize($sIndex, ['allowed_classes' => false], false);
			if(!is_array($aIndex)) {
				continue;
			}
			foreach($aIndex as $aItem) {
				if(isset($aItem['user_id']) && (int)$aItem['user_id'] > 0) {
					$aWanted[(int)$aItem['user_id']] = true;
				}
			}
		}
		if(count($aWanted) === 0) {
			return [];
		}

		$oSearch = DBObjectSearch::FromOQL('SELECT User WHERE id IN (:ids)');
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch, [], ['ids' => array_keys($aWanted)]);
		$aExisting = [];
		while($oUser = $oSet->Fetch()) {
			$aExisting[(int)$oUser->GetKey()] = true;
		}

		return $aExisting;
	}

	/**
	 * Creates the records of one case log, in one transaction, and checks them by reading them back.
	 *
	 * @param string $sHostClass
	 * @param int $iHostId
	 * @param string $sAttCode
	 * @param array $aEntries Oldest first.
	 * @param array $aExistingUsers
	 *
	 * @return int[] Ids of the records, in the order of the entries.
	 * @throws \CoreException
	 */
	protected static function WriteHost(string $sHostClass, int $iHostId, string $sAttCode, array $aEntries, array $aExistingUsers): array {
		$bOwnTransaction = !CMDBSource::IsInsideTransaction();
		if($bOwnTransaction) {
			CMDBSource::Query('START TRANSACTION');
		}
		try {
			$aIds = [];
			foreach($aEntries as $aEntry) {
				$oRecord = MetaModel::NewObject('CaseLogEntry');
				$oRecord->Set('host_class', $sHostClass);
				$oRecord->Set('host_id', $iHostId);
				$oRecord->Set('attcode', $sAttCode);
				$oRecord->Set('date', $aEntry['date']);
				$iUserId = (int)($aEntry['user_id'] ?? 0);
				$oRecord->Set('user_id', isset($aExistingUsers[$iUserId]) ? $iUserId : 0);
				$oRecord->Set('user_name', $aEntry['user_name']);
				$oRecord->Set('format', $aEntry['format']);
				$oRecord->Set('message', $aEntry['message']);
				$oRecord->Set('extra', CaseLogEntry::EncodeExtra($aEntry['extra']));
				$aIds[] = (int)$oRecord->DBInsertNoReload();
			}

			// - Read back and compare, in the order of the entries.
			$oSearch = new DBObjectSearch('CaseLogEntry');
			$oSearch->AddCondition('host_class', $sHostClass);
			$oSearch->AddCondition('host_id', $iHostId);
			$oSearch->AddCondition('attcode', $sAttCode);
			$oSearch->AllowAllData();
			$oSet = new DBObjectSet($oSearch, ['id' => true]);
			$i = 0;
			while($oRecord = $oSet->Fetch()) {
				if(!isset($aEntries[$i]) || (string)$oRecord->Get('message') !== $aEntries[$i]['message'] || (int)$oRecord->GetKey() !== $aIds[$i]) {
					throw new CoreException("Case log migration: entry $i of $sHostClass::$iHostId / $sAttCode does not read back identically");
				}
				$i++;
			}
			if($i !== count($aEntries)) {
				throw new CoreException("Case log migration: $sHostClass::$iHostId / $sAttCode has $i entries after the migration instead of ".count($aEntries));
			}

			if($bOwnTransaction) {
				CMDBSource::Query('COMMIT');
			}
		}
		catch(Exception $e) {
			if($bOwnTransaction) {
				CMDBSource::Query('ROLLBACK');
			}
			throw $e;
		}

		return $aIds;
	}

	/**
	 * Links the history of the case log changes to the entries: sets the entry on each change operation and the change and origin on the entries.
	 *
	 * The position of an entry in the legacy index (kept by the change operation) gives the entry.
	 *
	 * @param string $sHostClass
	 * @param string $sAttCode
	 * @param array $aHosts Host id => [entries, record ids].
	 */
	protected static function MapChangeHistory(string $sHostClass, string $sAttCode, array $aHosts): void {
		$oSearch = DBObjectSearch::FromOQL('SELECT CMDBChangeOpSetAttributeCaseLog WHERE objclass = :objclass AND attcode = :attcode AND objkey IN (:ids)');
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch, ['id' => true], ['objclass' => $sHostClass, 'attcode' => $sAttCode, 'ids' => array_keys($aHosts)]);

		// - Position in the legacy index => record id, per host (only entries that had a date were in the index).
		$aPositions = [];
		foreach($aHosts as $iHostId => [$aEntries, $aIds]) {
			$iPosition = 0;
			foreach($aEntries as $i => $aEntry) {
				if($aEntry['date'] !== null) {
					$aPositions[$iHostId][$iPosition++] = $aIds[$i];
				}
			}
		}

		$aEntryLinked = [];
		$aOrigins = [];
		while($oChangeOp = $oSet->Fetch()) {
			$iHostId = (int)$oChangeOp->Get('objkey');
			$iPosition = (int)$oChangeOp->Get('lastentry');
			if(!isset($aPositions[$iHostId][$iPosition])) {
				static::$aReport['unmapped_changes']++;
				continue;
			}
			$iEntryId = $aPositions[$iHostId][$iPosition];
			$oChangeOp->Set('entry_id', $iEntryId);
			$oChangeOp->DBUpdate();
			static::$aReport['mapped_changes']++;

			if(isset($aEntryLinked[$iEntryId])) {
				continue;
			}
			$aEntryLinked[$iEntryId] = true;
			$iChangeId = (int)$oChangeOp->Get('change');
			if($iChangeId <= 0) {
				continue;
			}
			if(!array_key_exists($iChangeId, $aOrigins)) {
				$oChange = MetaModel::GetObject('CMDBChange', $iChangeId, false, true);
				$aOrigins[$iChangeId] = ($oChange === null) ? null : $oChange->Get('origin');
			}
			if($aOrigins[$iChangeId] === null) {
				continue;
			}
			$oEntry = MetaModel::GetObject('CaseLogEntry', $iEntryId, false, true);
			if($oEntry !== null) {
				$oEntry->Set('change_id', $iChangeId);
				$oEntry->Set('origin', $aOrigins[$iChangeId]);
				$oEntry->DBUpdate();
			}
		}
	}

	protected static function Log(string $sMessage): void {
		if(class_exists('SetupLog')) {
			SetupLog::Info("|  $sMessage");
		}
	}

	protected static function LogWarning(string $sMessage): void {
		if(class_exists('SetupLog')) {
			SetupLog::Warning("|  $sMessage");
		}
	}
}
