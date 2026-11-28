<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Test\UnitTest\Core;

use CaseLogEntry;
use CaseLogMigration;
use CaseLogSearchHelper;
use Combodo\iTop\Test\UnitTest\ItopDataTestCase;
use DBObjectSearch;
use DBObjectSet;
use MetaModel;
use ormCaseLog;

/**
 * Tests of the case log entries stored as one record each.
 *
 * @covers \CaseLogEntry
 * @covers \ormCaseLog
 * @covers \CaseLogMigration
 * @covers \CaseLogSearchHelper
 */
class CaseLogEntryTest extends ItopDataTestCase {

	public const CREATE_TEST_ORG = true;

	/**
	 * @param int $iHostId
	 * @param string $sAttCode
	 *
	 * @return int Number of saved entries.
	 */
	protected function CountSavedEntries(int $iHostId, string $sAttCode = 'public_log'): int {
		$oSearch = new DBObjectSearch('CaseLogEntry');
		$oSearch->AddCondition('host_class', 'UserRequest');
		$oSearch->AddCondition('host_id', $iHostId);
		$oSearch->AddCondition('attcode', $sAttCode);
		$oSearch->AllowAllData();

		return (new DBObjectSet($oSearch))->Count();
	}

	/**
	 * Adds an entry to a case log of a saved object and saves it.
	 *
	 * @param \DBObject $oObject
	 * @param string $sAttCode
	 * @param string $sText
	 * @param string $sUserName
	 * @param int $iUserId
	 */
	protected function AddEntry(\DBObject $oObject, string $sAttCode, string $sText, string $sUserName = 'Alice', int $iUserId = 1): void {
		$oLog = $oObject->Get($sAttCode);
		$oLog->AddLogEntry($sText, $sUserName, $iUserId);
		$oObject->Set($sAttCode, $oLog);
		$oObject->DBUpdate();
	}

	public function testIndexStartsWithHostIdAndHasShortPrefixes(): void {
		$aIndexes = MetaModel::DBGetIndexes('CaseLogEntry');
		$this->assertContains(['host_id', 'host_class', 'attcode'], $aIndexes);
		$this->assertSame(24, MetaModel::GetAttributeDef('CaseLogEntry', 'host_class')->GetIndexLength());
		$this->assertSame(24, MetaModel::GetAttributeDef('CaseLogEntry', 'attcode')->GetIndexLength());
	}

	public function testEntriesArePersistedAndReadBack(): void {
		$oRequest = $this->CreateUserRequest(1);
		$iId = (int)$oRequest->GetKey();
		$this->assertSame(0, $this->CountSavedEntries($iId));

		$this->AddEntry($oRequest, 'public_log', 'First', 'Alice', 11);
		$this->AddEntry($oRequest, 'public_log', 'Second', 'Bob', 12);

		$this->assertSame(2, $this->CountSavedEntries($iId));

		$oReloaded = MetaModel::GetObject('UserRequest', $iId, true, true);
		$oLog = $oReloaded->Get('public_log');
		$this->assertSame(2, $oLog->GetEntryCount());
		$aEntries = $oLog->GetAsArray();
		$this->assertCount(2, $aEntries);
		// - Newest first.
		$this->assertSame('Bob', $aEntries[0]['user_login']);
		$this->assertSame('Alice', $aEntries[1]['user_login']);
		$this->assertStringContainsString('First', $oLog->GetText());
		$this->assertStringContainsString('Second', $oLog->GetText());
	}

	public function testSameUserEntriesAreMergedBeforeSave(): void {
		$oRequest = $this->CreateUserRequest(2);
		$oLog = $oRequest->Get('public_log');
		$oLog->AddLogEntry('one', 'Alice', 11);
		$oLog->AddLogEntry('two', 'Alice', 11);
		$oRequest->Set('public_log', $oLog);
		$oRequest->DBUpdate();

		$this->assertSame(1, $this->CountSavedEntries((int)$oRequest->GetKey()));
	}

	public function testLogsOfSameHostAreSeparatedByAttribute(): void {
		$oRequest = $this->CreateUserRequest(3);
		$this->AddEntry($oRequest, 'public_log', 'visible to the caller');
		$this->AddEntry($oRequest, 'private_log', 'internal note');

		$iId = (int)$oRequest->GetKey();
		$this->assertSame(1, $this->CountSavedEntries($iId, 'public_log'));
		$this->assertSame(1, $this->CountSavedEntries($iId, 'private_log'));

		$oReloaded = MetaModel::GetObject('UserRequest', $iId, true, true);
		$this->assertStringContainsString('visible to the caller', $oReloaded->Get('public_log')->GetText());
		$this->assertStringNotContainsString('internal note', $oReloaded->Get('public_log')->GetText());
	}

	public function testEntriesOfOtherHostsAreNotMixed(): void {
		$oFirst = $this->CreateUserRequest(4);
		$oSecond = $this->CreateUserRequest(5);
		$this->AddEntry($oFirst, 'public_log', 'only for the first');

		$oReloaded = MetaModel::GetObject('UserRequest', (int)$oSecond->GetKey(), true, true);
		$this->assertTrue($oReloaded->Get('public_log')->IsEmpty());
	}

	public function testEntriesAreDeletedWithTheirHost(): void {
		$oRequest = $this->CreateUserRequest(6);
		$iId = (int)$oRequest->GetKey();
		$this->AddEntry($oRequest, 'public_log', 'to be removed');
		$this->assertSame(1, $this->CountSavedEntries($iId));

		$oRequest->DBDelete();
		$this->assertSame(0, $this->CountSavedEntries($iId));
	}

	public function testCloneGetsItsOwnCopyOfTheEntries(): void {
		$oRequest = $this->CreateUserRequest(7);
		$this->AddEntry($oRequest, 'public_log', 'original text');

		$oClone = MetaModel::NewObject('UserRequest');
		$oClone->Set('org_id', $oRequest->Get('org_id'));
		$oClone->Set('caller_id', $oRequest->Get('caller_id'));
		$oClone->Set('title', 'clone');
		$oClone->Set('description', 'clone');
		$oClone->Set('public_log', $oRequest->Get('public_log')->CopyAsNew());
		$iCloneId = $oClone->DBInsert();

		$this->assertSame(1, $this->CountSavedEntries((int)$oRequest->GetKey()));
		$this->assertSame(1, $this->CountSavedEntries($iCloneId));

		// - Changing the clone does not touch the original.
		$this->AddEntry($oClone, 'public_log', 'only in the clone', 'Bob', 12);
		$this->assertSame(1, $this->CountSavedEntries((int)$oRequest->GetKey()));
		$this->assertSame(2, $this->CountSavedEntries($iCloneId));
	}

	public function testCopyAsNewDoesNotShareState(): void {
		$oLog = new ormCaseLog();
		$oLog->AddLogEntry('base', 'Alice', 11);
		$oCopy = $oLog->CopyAsNew();
		$oCopy->AddLogEntry('extra', 'Bob', 12);

		$this->assertSame(1, $oLog->GetEntryCount());
		$this->assertSame(2, $oCopy->GetEntryCount());
	}

	public function testHistoryPointsToTheEntry(): void {
		$oRequest = $this->CreateUserRequest(8);
		$this->AddEntry($oRequest, 'public_log', 'tracked');

		$oSearch = new DBObjectSearch('CMDBChangeOpSetAttributeCaseLog');
		$oSearch->AddCondition('objclass', 'UserRequest');
		$oSearch->AddCondition('objkey', (int)$oRequest->GetKey());
		$oSearch->AddCondition('attcode', 'public_log');
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch);
		$this->assertGreaterThan(0, $oSet->Count());
		$oChangeOp = $oSet->Fetch();
		$this->assertGreaterThan(0, (int)$oChangeOp->Get('entry_id'));
		$this->assertStringContainsString('tracked', $oChangeOp->GetDescription());
	}

	public function testGlobalSearchFindsTextInCaseLog(): void {
		$oRequest = $this->CreateUserRequest(9);
		$this->AddEntry($oRequest, 'public_log', 'a very particular zebra sentence');
		$oOther = $this->CreateUserRequest(10);
		$this->AddEntry($oOther, 'public_log', 'something else entirely');

		$oSearch = new DBObjectSearch('UserRequest');
		$oSearch->AddCondition_FullText('zebra');
		$oSet = new DBObjectSet($oSearch);
		$aKeys = [];
		while($oObj = $oSet->Fetch()) {
			$aKeys[] = (int)$oObj->GetKey();
		}
		$this->assertContains((int)$oRequest->GetKey(), $aKeys);
		$this->assertNotContains((int)$oOther->GetKey(), $aKeys);
	}

	public function testSearchPatternEscapesWildcards(): void {
		$this->assertSame('%50\\%%', CaseLogSearchHelper::MakeLikePattern('50%'));
		$this->assertSame('%a\\_b%', CaseLogSearchHelper::MakeLikePattern('a_b'));
	}

	public function testExcerptContainsTheNeedle(): void {
		$sText = str_repeat('filler ', 100).'needle'.str_repeat(' filler', 100);
		$sExcerpt = CaseLogSearchHelper::MakeExcerpt(['format' => 'text', 'message' => $sText], ['needle']);
		$this->assertStringContainsString('needle', $sExcerpt);
		$this->assertLessThan(strlen($sText), strlen($sExcerpt));
	}

	public function testLegacyValueIsParsedIntoEntries(): void {
		$aIndex = [
			['user_name' => 'Alice', 'user_id' => 11, 'date' => mktime(10, 0, 0, 1, 5, 2024), 'text_length' => 5, 'separator_length' => 0, 'format' => 'text'],
		];
		$oLog = new ormCaseLog('Hello', $aIndex);
		$this->assertSame(1, $oLog->GetEntryCount());
		$this->assertSame('Hello', $oLog->GetAllEntries()[0]['message']);
		$this->assertSame('Alice', $oLog->GetAllEntries()[0]['user_name']);
	}

	public function testMigrationParsesConsistentLegacyRow(): void {
		$aIndex = [
			['user_name' => 'Alice', 'user_id' => 11, 'date' => 1700000000, 'text_length' => 3, 'separator_length' => 0, 'format' => 'text'],
		];
		[$aEntries, $bConsistent] = CaseLogMigration::ParseRow('abc', serialize($aIndex));
		$this->assertTrue($bConsistent);
		$this->assertCount(1, $aEntries);
		$this->assertSame('abc', $aEntries[0]['message']);
	}

	public function testMigrationKeepsInconsistentLegacyRowAsOneEntry(): void {
		$aIndex = [
			['user_name' => 'Alice', 'user_id' => 11, 'date' => 1700000000, 'text_length' => 999, 'separator_length' => 0, 'format' => 'text'],
		];
		[$aEntries, $bConsistent] = CaseLogMigration::ParseRow('short', serialize($aIndex));
		$this->assertFalse($bConsistent);
		$this->assertCount(1, $aEntries);
		$this->assertSame('short', $aEntries[0]['message']);
		$this->assertSame(['migration' => 'unparsed'], $aEntries[0]['extra']);
	}

	public function testMigrationKeepsCorruptIndexAsOneEntry(): void {
		[$aEntries, $bConsistent] = CaseLogMigration::ParseRow('some text', 'not a serialized value');
		$this->assertFalse($bConsistent);
		$this->assertCount(1, $aEntries);
		$this->assertSame('some text', $aEntries[0]['message']);
	}

	public function testMigrationKeepsOrderAndText(): void {
		// - The legacy text starts with the latest entry, the index lists the oldest first.
		$sLog = 'secondfirst';
		$aIndex = [
			['user_name' => 'Alice', 'user_id' => 11, 'date' => 1700000000, 'text_length' => 5, 'separator_length' => 0, 'format' => 'text'],
			['user_name' => 'Bob', 'user_id' => 12, 'date' => 1700000100, 'text_length' => 6, 'separator_length' => 0, 'format' => 'text'],
		];
		[$aEntries] = CaseLogMigration::ParseRow($sLog, serialize($aIndex));
		$this->assertCount(2, $aEntries);
		// - Entries are returned oldest first.
		$this->assertSame(['first', 'second'], array_column($aEntries, 'message'));
		$this->assertSame(['Alice', 'Bob'], array_column($aEntries, 'user_name'));
	}

	public function testEncodeExtra(): void {
		$this->assertNull(CaseLogEntry::EncodeExtra([]));
		$this->assertSame('{"message_id":"é/x"}', CaseLogEntry::EncodeExtra(['message_id' => 'é/x']));
	}
}
