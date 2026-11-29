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

use Combodo\iTop\Application\UI\Base\Component\CollapsibleSection\CollapsibleSectionUIBlockFactory;
use Combodo\iTop\Application\UI\Base\Component\Html\Html;
use Combodo\iTop\Application\UI\Base\iUIBlock;
use Combodo\iTop\Application\UI\Base\Layout\UIContentBlockUIBlockFactory;
use Combodo\iTop\Application\WebPage\WebPage;
use Combodo\iTop\Renderer\BlockRenderer;

define('CASELOG_VISIBLE_ITEMS', 2);
define('CASELOG_SEPARATOR', "\n".'========== %1$s : %2$s (%3$d) ============'."\n\n");


/**
 * Value of a "case log" attribute: the successive entries of a log.
 *
 * The entries are stored as one database record each (class CaseLogEntry). The value is bound to its host object
 * (class, key and attribute code), loads the entries on demand and keeps the entries added since the last save
 * in memory until the host object is written.
 *
 * Entries are described by arrays with the following keys:
 * - id: key of the CaseLogEntry record, null as long as the entry is not saved.
 * - date: date and time in the internal format, null for the text of a log that had no entry structure (remainder of a migrated text attribute).
 * - user_name: displayed author.
 * - user_id: key of the user account or null.
 * - on_behalf_of: name given explicitly by the caller, or null.
 * - format: text or html.
 * - message: body of the entry.
 * - change_id: key of the CMDBChange of the save, or null.
 * - origin: origin of the change, or null.
 * - extra: array of metadata of extensions.
 *
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */
class ormCaseLog {

	/**
	 * @var string "plain text" format for the log
	 * @since 3.0.0
	 */
	public const ENUM_FORMAT_TEXT = 'text';
	/**
	 * @var string "HTML" format for the log
	 * @since 3.0.0
	 */
	public const ENUM_FORMAT_HTML = 'html';

	/** @var string Class of the host object, empty as long as the value is not bound. */
	protected $m_sHostClass = '';
	/** @var int Key of the host object, 0 as long as the host object is not saved. */
	protected $m_iHostId = 0;
	/** @var string Attribute code of the case log in the host class. */
	protected $m_sAttCode = '';

	/** @var array Saved entries, oldest first (valid when $m_bLoaded is true). */
	protected $m_aEntries = [];
	/** @var bool True when the saved entries have been read from the database. */
	protected $m_bLoaded = false;
	/** @var int|null Number of saved entries when known without loading them. */
	protected $m_iSavedCount = null;
	/** @var array Entries added since the last save, oldest first. */
	protected $m_aPending = [];
	/** @var bool True when the saved entries are replaced by the pending ones when saving. */
	protected $m_bReplaceAll = false;
	/** @var bool */
	protected $m_bModified = false;

	/**
	 * Initializes the log, optionally from the legacy storage format (text + index).
	 * The legacy format is only kept as an input for the migration and for third party code
	 * building a value from a string.
	 *
	 * @param string|null $sLog The text of the whole case log in the legacy format.
	 * @param array $aIndex The case log index in the legacy format.
	 */
	public function __construct($sLog = '', $aIndex = []) {
		$this->m_bLoaded = true;
		$this->m_iSavedCount = 0;
		if((string)$sLog !== '' || count($aIndex) > 0) {
			// - Entries coming from a legacy value are considered as not saved yet.
			$this->m_aPending = ormCaseLogLegacyReader::Parse((string)$sLog, $aIndex);
			$this->m_bReplaceAll = true;
		}
	}

	/**
	 * Creates the value for a host object that is, or will be, stored in the database.
	 *
	 * @param string $sHostClass
	 * @param int $iHostId 0 when the host object is not saved yet.
	 * @param string $sAttCode
	 *
	 * @return \ormCaseLog
	 */
	public static function MakeBound(string $sHostClass, int $iHostId, string $sAttCode): ormCaseLog {
		$oCaseLog = new ormCaseLog();
		$oCaseLog->BindTo($sHostClass, $iHostId, $sAttCode);

		return $oCaseLog;
	}

	/**
	 * Binds the value to a host object. The saved entries are read when needed.
	 *
	 * @param string $sHostClass
	 * @param int $iHostId 0 when the host object is not saved yet.
	 * @param string $sAttCode
	 */
	public function BindTo(string $sHostClass, int $iHostId, string $sAttCode): void {
		$bSameHost = ($this->m_sHostClass === $sHostClass) && ($this->m_iHostId === $iHostId) && ($this->m_sAttCode === $sAttCode);
		$this->m_sHostClass = $sHostClass;
		$this->m_iHostId = $iHostId;
		$this->m_sAttCode = $sAttCode;
		if($bSameHost) {
			return;
		}
		if($iHostId > 0 && !$this->m_bReplaceAll) {
			// - Saved entries have to be read from the database.
			$this->m_bLoaded = false;
			$this->m_iSavedCount = null;
			$this->m_aEntries = [];
		}
	}

	/**
	 * @return bool True when the value is bound to a host object.
	 */
	public function IsBound(): bool {
		return $this->m_sHostClass !== '';
	}

	/**
	 * Gives the text of the log in the legacy format, or as plain text.
	 *
	 * @param bool $bConvertToPlainText
	 *
	 * @return string
	 */
	public function GetText($bConvertToPlainText = false) {
		if($bConvertToPlainText) {
			// Rebuild the log, but filtering any HTML markup for the all {@see static::ENUM_FORMAT_HTML} entries in the log
			return $this->GetAsPlainText();
		}

		return $this->BuildLegacyText($this->GetAllEntries());
	}

	/**
	 * @param array $aEntries Entries, oldest first.
	 *
	 * @return string Text in the legacy format: latest entry first, each one preceded by a separator.
	 */
	protected function BuildLegacyText(array $aEntries): string {
		$sLog = '';
		foreach($aEntries as $aEntry) {
			$sLog = $this->BuildLegacySeparator($aEntry).$aEntry['message'].$sLog;
		}

		return $sLog;
	}

	/**
	 * @param array $aEntry
	 *
	 * @return string Separator of the legacy format, empty for an entry without date.
	 */
	protected function BuildLegacySeparator(array $aEntry): string {
		if($aEntry['date'] === null) {
			return '';
		}

		return sprintf(CASELOG_SEPARATOR, $aEntry['date'], $aEntry['user_name'], $aEntry['user_id']);
	}

	public static function FromJSON($oJson) {
		if(!isset($oJson->items)) {
			throw new Exception("Missing 'items' elements");
		}
		$oCaseLog = new ormCaseLog();
		// - The entries given replace the ones that are already saved.
		$oCaseLog->m_bReplaceAll = true;
		foreach($oJson->items as $oItem) {
			$oCaseLog->AddLogEntryFromJSON($oItem);
		}

		return $oCaseLog;
	}

	/**
	 * Return a value that will be further JSON encoded
	 */
	public function GetForJSON() {
		// Order by ascending date
		$aRet = ['entries' => array_reverse($this->GetAsArray())];

		return $aRet;
	}

	/**
	 * Return all the data, in a format that is suitable for programmatic usages:
	 * -> dates not formatted
	 * -> to preserve backward compatibility, to the returned structure must grow (new array entries)
	 *
	 * Format:
	 * array (
	 *    array (
	 *       'id' => <id of the entry, null if not saved yet>
	 *       'origin' => <origin of the change that added the entry (see CMDBChangeOrigin), null if unknown>
	 *       'change_id' => <id of the CMDBChange that added the entry, null if unknown>
	 *       'date' => <yyyy-mm-dd hh:mm:ss>,
	 *       'user_login' => <user friendly name>
	 *       'user_id' => OPTIONAL <id of the user account (caution: the object might have been deleted since)>
	 *       'message' => <message as plain text (CR/LF), empty if message_html is given>
	 *       'message_html' => <message with HTML markup, empty if message is given>
	 *    )
	 *
	 * @return array Latest entry first.
	 * @throws DictExceptionMissingString
	 */
	public function GetAsArray() {
		$aResult = [];
		foreach(array_reverse($this->GetAllEntries()) as $aEntry) {
			if($aEntry['format'] === static::ENUM_FORMAT_HTML) {
				$sHtmlEntry = InlineImage::FixUrls($aEntry['message']);
				$sTextEntry = utils::HtmlToText($sHtmlEntry);
			}
			else {
				$sTextEntry = $aEntry['message'];
				$sHtmlEntry = utils::TextToHtml($sTextEntry);
			}
			$aResult[] = [
				'id' => $aEntry['id'],
				'origin' => $aEntry['origin'],
				'change_id' => $aEntry['change_id'],
				'date' => $aEntry['date'] ?? '',
				'user_login' => $aEntry['user_name'],
				'user_id' => $aEntry['date'] === null ? 0 : $aEntry['user_id'],
				'message' => $sTextEntry,
				'message_html' => $sHtmlEntry,
			];
		}

		return $aResult;
	}

	/**
	 * Returns a "plain text" version of the log (equivalent to the text of the legacy format) where all the HTML markup from the {@see static::ENUM_FORMAT_HTML} entries have been removed
	 *
	 * @return string
	 */
	public function GetAsPlainText() {
		$sPlainText = '';
		$aJSON = $this->GetForJSON();
		foreach($aJSON['entries'] as $aData) {
			$sSeparator = sprintf(CASELOG_SEPARATOR, $aData['date'], $aData['user_login'], $aData['user_id']);
			$sPlainText .= $sSeparator.$aData['message'];
		}

		return $sPlainText;
	}

	/**
	 * Gives the index in the legacy format.
	 *
	 * @deprecated 3.2.4 The index does not exist anymore, entries are stored as separate records. Use {@see GetAsArray()}.
	 *
	 * @return array One element per entry, oldest first.
	 */
	public function GetIndex() {
		$aIndex = [];
		foreach($this->GetAllEntries() as $aEntry) {
			if($aEntry['date'] === null) {
				continue;
			}
			$aIndex[] = [
				'user_name' => $aEntry['user_name'],
				'user_id' => $aEntry['user_id'],
				'date' => strtotime($aEntry['date']),
				'text_length' => strlen($aEntry['message']),
				'separator_length' => strlen($this->BuildLegacySeparator($aEntry)),
				'format' => $aEntry['format'],
			];
		}

		return $aIndex;
	}

	public function __toString() {
		if($this->IsEmpty()) {
			return '';
		}

		return $this->GetText();
	}

	/**
	 * @return bool True when the log has no entry at all.
	 */
	public function IsEmpty() {
		return $this->GetEntryCount() === 0;
	}

	/**
	 * @return int The number of entries in this log
	 * @since 3.0.0
	 */
	public function GetEntryCount(): int {
		if($this->m_bLoaded) {
			return count($this->m_aEntries) + count($this->m_aPending);
		}
		if($this->m_iSavedCount === null) {
			$this->m_iSavedCount = $this->CountSavedEntries();
		}

		return $this->m_iSavedCount + count($this->m_aPending);
	}

	/**
	 * @return int Number of entries added since the last save.
	 */
	public function GetPendingEntryCount(): int {
		return count($this->m_aPending);
	}

	/**
	 * @return bool True when the content differs from what is saved.
	 */
	public function IsModified(): bool {
		return $this->m_bModified || $this->m_bReplaceAll;
	}

	public function ClearModifiedFlag() {
		$this->m_bModified = false;
	}

	/**
	 * Gives a short value that changes when the log changes, without loading the entries.
	 *
	 * @return string
	 */
	public function GetFingerprint(): string {
		// - Only what is known without reading the database: a saved log is equal to itself until entries are added or replaced.
		$aParts = [$this->m_bReplaceAll ? 'R' : 'A', count($this->m_aPending)];
		foreach($this->m_aPending as $aEntry) {
			$aParts[] = md5($aEntry['date'].'|'.$aEntry['user_name'].'|'.$aEntry['message']);
		}

		return implode('#', $aParts);
	}

	/**
	 * @return array All entries, oldest first (saved ones, then the ones added since).
	 */
	public function GetAllEntries(): array {
		$this->LoadSavedEntries();

		return array_merge($this->m_aEntries, $this->m_aPending);
	}

	/**
	 * Gives a page of the saved entries, latest first, without loading the whole log.
	 *
	 * @param int $iLimit
	 * @param int|null $iBeforeId Only the entries older than the entry with this id are returned.
	 *
	 * @return array Entries (see class description), latest first.
	 */
	public function GetSavedEntriesPage(int $iLimit, ?int $iBeforeId = null): array {
		if($this->m_iHostId <= 0 || $this->m_bReplaceAll) {
			return [];
		}
		$oSearch = $this->MakeSavedEntriesSearch();
		if($iBeforeId !== null) {
			$oSearch->AddCondition('id', $iBeforeId, '<');
		}
		$oSet = new DBObjectSet($oSearch, ['id' => false]);
		$oSet->SetLimit($iLimit);
		$aEntries = [];
		while($oEntry = $oSet->Fetch()) {
			$aEntries[] = static::MakeEntryFromObject($oEntry);
		}

		return $aEntries;
	}

	/**
	 * Produces an HTML representation, aimed at being used within an email
	 */
	public function GetAsEmailHtml() {
		$sStyleCaseLogHeader = '';
		$sStyleCaseLogEntry = '';

		$sHtml = '<table style="width:100%;table-layout:fixed"><tr><td>'; // Use table-layout:fixed to force the with to be independent from the actual content
		$aEntries = $this->GetAllEntries();
		$bHasStructuredEntries = $this->HasStructuredEntries($aEntries);
		foreach(array_reverse($aEntries) as $aEntry) {
			if($aEntry['date'] === null) {
				// Process the case of an eventual remainder (quick migration of AttributeText fields)
				$sTextEntry = str_replace(["\r\n", "\n", "\r"], '<br/>', utils::EscapeHtml($aEntry['message']));
				if(!$bHasStructuredEntries) {
					$sHtml .= '<div class="caselog_entry" style="'.$sStyleCaseLogEntry.'"">';
					$sHtml .= $sTextEntry;
					$sHtml .= '</div>';
				}
				else {
					$sHtml .= '<div class="caselog_header" style="'.$sStyleCaseLogHeader.'">';
					$sHtml .= Dict::S('UI:CaseLog:InitialValue');
					$sHtml .= '</div>';
					$sHtml .= '<div class="caselog_entry" style="'.$sStyleCaseLogEntry.'">';
					$sHtml .= $sTextEntry;
					$sHtml .= '</div>';
				}
				continue;
			}

			$sTextEntry = $aEntry['message'];
			$sCSSClass = 'caselog_entry_html';
			if($aEntry['format'] === static::ENUM_FORMAT_TEXT) {
				$sCSSClass = 'caselog_entry';
				$sTextEntry = str_replace(["\r\n", "\n", "\r"], '<br/>', utils::EscapeHtml($sTextEntry));
			}
			else {
				$sTextEntry = InlineImage::FixUrls($sTextEntry);
			}

			$sEntry = '<div class="caselog_header" style="'.$sStyleCaseLogHeader.'">';
			$sDate = static::FormatDate($aEntry['date'], (string)AttributeDateTime::GetFormat());
			$sEntry .= sprintf(Dict::S('UI:CaseLog:Header_Date_UserName'), '<span class="caselog_header_date">'.$sDate.'</span>', '<span class="caselog_header_user">'.$aEntry['user_name'].'</span>');
			$sEntry .= '</div>';
			$sEntry .= '<div class="'.$sCSSClass.'" style="'.$sStyleCaseLogEntry.'">';
			$sEntry .= $sTextEntry;
			$sEntry .= '</div>';
			$sHtml .= $sEntry;
		}
		$sHtml .= '</td></tr></table>';

		return $sHtml;
	}

	/**
	 * Produces an HTML representation, aimed at being used to produce a PDF with TCPDF (no table)
	 */
	public function GetAsSimpleHtml($aTransfoHandler = null) {
		$sStyleCaseLogEntry = '';

		$sHtml = '<ul class="case_log_simple_html">';
		$aEntries = $this->GetAllEntries();
		$bHasStructuredEntries = $this->HasStructuredEntries($aEntries);
		foreach(array_reverse($aEntries) as $aEntry) {
			if($aEntry['date'] === null) {
				// Process the case of an eventual remainder (quick migration of AttributeText fields)
				$sTextEntry = str_replace(["\r\n", "\n", "\r"], '<br/>', utils::EscapeHtml($aEntry['message']));
				if(!$bHasStructuredEntries) {
					$sHtml .= '<li>';
					$sHtml .= $sTextEntry;
					$sHtml .= '</li>';
				}
				else {
					$sHtml .= '<li>';
					$sHtml .= Dict::S('UI:CaseLog:InitialValue');
					$sHtml .= '<div class="case_log_simple_html_entry" style="'.$sStyleCaseLogEntry.'">';
					$sHtml .= $sTextEntry;
					$sHtml .= '</div>';
					$sHtml .= '</li>';
				}
				continue;
			}

			$sTextEntry = $aEntry['message'];
			$sCSSClass = 'case_log_simple_html_entry_html';
			if($aEntry['format'] === static::ENUM_FORMAT_TEXT) {
				$sCSSClass = 'case_log_simple_html_entry';
				$sTextEntry = str_replace(["\r\n", "\n", "\r"], '<br/>', utils::EscapeHtml($sTextEntry));
				if(!is_null($aTransfoHandler)) {
					$sTextEntry = call_user_func($aTransfoHandler, $sTextEntry);
				}
			}
			else {
				if(!is_null($aTransfoHandler)) {
					$sTextEntry = call_user_func($aTransfoHandler, $sTextEntry, true /* wiki "links" only */);
				}
				$sTextEntry = InlineImage::FixUrls($sTextEntry);
			}

			$sEntry = '<li>';
			$sDate = static::FormatDate($aEntry['date'], (string)AttributeDateTime::GetFormat());
			$sEntry .= sprintf(Dict::S('UI:CaseLog:Header_Date_UserName'), '<span class="caselog_header_date">'.$sDate.'</span>', '<span class="caselog_header_user">'.$aEntry['user_name'].'</span>');
			$sEntry .= '<div class="'.$sCSSClass.'" style="'.$sStyleCaseLogEntry.'">';
			$sEntry .= $sTextEntry;
			$sEntry .= '</div>';
			$sEntry .= '</li>';
			$sHtml .= $sEntry;
		}
		$sHtml .= '</ul>';

		return $sHtml;
	}

	/**
	 * Produces an HTML representation, aimed at being used within the iTop framework
	 */
	public function GetAsHTML(WebPage $oP = null, $bEditMode = false, $aTransfoHandler = null) {
		$bPrintableVersion = (utils::ReadParam('printable', '0') == '1');

		$oBlock = UIContentBlockUIBlockFactory::MakeStandard(null, ['ibo-caselog-list']);
		$aEntries = $this->GetAllEntries();
		$bHasStructuredEntries = $this->HasStructuredEntries($aEntries);
		if($bEditMode && $this->m_bModified && count($aEntries) > 0 && $aEntries[count($aEntries) - 1]['date'] !== null) {
			// Don't display the latest entry, that is still considered as editable
			array_pop($aEntries);
		}
		$aEntries = array_reverse($aEntries);
		$iStructuredCount = 0;
		foreach($aEntries as $aEntry) {
			if($aEntry['date'] !== null) {
				$iStructuredCount++;
			}
		}
		$iRank = 0;
		foreach($aEntries as $aEntry) {
			if($aEntry['date'] === null) {
				// Process the case of an eventual remainder (quick migration of AttributeText fields)
				// In this case the format is always "text"
				$sTextEntry = str_replace(["\r\n", "\n", "\r"], '<br/>', utils::EscapeHtml($aEntry['message']));
				if(!is_null($aTransfoHandler)) {
					$sTextEntry = call_user_func($aTransfoHandler, $sTextEntry);
				}
				if(!$bHasStructuredEntries) {
					$oCollapsibleBlock = CollapsibleSectionUIBlockFactory::MakeStandard('');
					$oCollapsibleBlock->SetOpenedByDefault(true);
				}
				else {
					$bIsOpen = !(!$bPrintableVersion && ($iStructuredCount - CASELOG_VISIBLE_ITEMS > 0));
					$oCollapsibleBlock = CollapsibleSectionUIBlockFactory::MakeStandard(Dict::S('UI:CaseLog:InitialValue'));
					$oCollapsibleBlock->SetOpenedByDefault($bIsOpen);
				}
				$oCollapsibleBlock->AddSubBlock(new Html($sTextEntry));
				$oBlock->AddSubBlock($oCollapsibleBlock);
				continue;
			}

			$bIsOpen = !(!$bPrintableVersion && ($iRank >= CASELOG_VISIBLE_ITEMS));
			$iRank++;
			$sTextEntry = $aEntry['message'];
			if($aEntry['format'] === static::ENUM_FORMAT_TEXT) {
				$sTextEntry = str_replace(["\r\n", "\n", "\r"], '<br/>', utils::EscapeHtml($sTextEntry));
				if(!is_null($aTransfoHandler)) {
					$sTextEntry = call_user_func($aTransfoHandler, $sTextEntry);
				}
			}
			else {
				if(!is_null($aTransfoHandler)) {
					$sTextEntry = call_user_func($aTransfoHandler, $sTextEntry, true /* wiki "links" only */);
				}
				$sTextEntry = InlineImage::FixUrls($sTextEntry);
			}

			$sDate = static::FormatDate($aEntry['date'], (string)AttributeDateTime::GetFormat());
			$oCollapsibleBlock = CollapsibleSectionUIBlockFactory::MakeStandard(sprintf(Dict::S('UI:CaseLog:Header_Date_UserName'), $sDate, $aEntry['user_name']));
			$oCollapsibleBlock->AddSubBlock(new Html($sTextEntry));
			$oCollapsibleBlock->SetOpenedByDefault($bIsOpen);
			$oBlock->AddSubBlock($oCollapsibleBlock);
		}
		$oBlockRenderer = new BlockRenderer($oBlock);
		$sHtml = $oBlockRenderer->RenderHtml();
		$sScript = $oBlockRenderer->RenderJsInlineRecursively($oBlock, iUIBlock::ENUM_JS_TYPE_ON_READY);
		$aJsFiles = $oBlockRenderer->GetJsFiles();
		if($sScript != '') {
			if($oP == null) {
				$sScript = '<script>'.$sScript.'</script>';
				$sHtml .= $sScript;
			}
			else {
				$oP->add_ready_script($sScript);
			}
		}
		// Ugly hack as we use a block and strip its content above, we'll also need JS files it depends on
		if(count($aJsFiles) > 0) {
			foreach($aJsFiles as $sFileAbsUrl) {
				if($oP === null) {
					$sScript = '<script src="'.$sFileAbsUrl.'"></></script>';
					$sHtml .= $sScript;
				}
				else {
					$oP->LinkScriptFromURI($sFileAbsUrl);
				}
			}
		}

		return $sHtml;
	}

	/**
	 * Add a new entry to the log or merge the given text into the currently modified entry
	 *
	 * The entry is saved when the host object is written.
	 *
	 * @param string $sText The text of the new entry
	 * @param string $sOnBehalfOf Display this name instead of current user name
	 * @param null|int $iOnBehalfOfId Use this UserId to author this Entry. If $sOnBehalfOf equals '', it'll be replaced by this User friendlyname
	 * @param string $sDateTime Date and time of the entry (any format understood by strtotime), now when empty.
	 *
	 * @throws \ArchivedObjectException
	 * @throws \CoreException
	 * @throws \OQLException
	 *
	 * @since 3.0.0 New $iOnBehalfOfId parameter
	 * @since 3.0.0 May throw \ArchivedObjectException exception
	 * @since 3.2.4 New $sDateTime parameter
	 */
	public function AddLogEntry(string $sText, $sOnBehalfOf = '', $iOnBehalfOfId = null, $sDateTime = '') {
		$sText = HTMLSanitizer::Sanitize($sText);
		$sDate = static::NormalizeDate((string)$sDateTime);
		$sExplicitName = ($sOnBehalfOf === '') ? null : $sOnBehalfOf;
		if($sOnBehalfOf == '' && $iOnBehalfOfId === null) {
			$sOnBehalfOf = UserRights::GetUserFriendlyName();
			$iUserId = UserRights::GetUserId();
		}
		elseif($iOnBehalfOfId !== null) {
			$iUserId = $iOnBehalfOfId;
			/* @var User $oUser */
			$oUser = MetaModel::GetObject('User', $iUserId, false, true);
			if($oUser !== null && $sOnBehalfOf === '') {
				$sOnBehalfOf = $oUser->GetFriendlyName();
			}
		}
		else {
			$iUserId = null;
		}

		$iLast = count($this->m_aPending) - 1;
		if($iLast >= 0 && $this->m_bModified && $this->m_aPending[$iLast]['user_name'] == $sOnBehalfOf) {
			// Append the new text to the previous one
			$this->m_aPending[$iLast]['message'] .= "\n".$sText;
		}
		else {
			$this->m_aPending[] = static::MakeEntry($sDate, $sOnBehalfOf, $iUserId, static::ENUM_FORMAT_HTML, $sText, $sExplicitName);
		}
		$this->m_bModified = true;
	}

	public function AddLogEntryFromJSON($oJson, $bCheckUserId = true) {
		if(isset($oJson->user_id)) {
			if(!UserRights::IsAdministrator()) {
				throw new Exception('Only administrators can set the user id', RestResult::UNAUTHORIZED);
			}
			if($bCheckUserId && ($oJson->user_id != 0)) {
				try {
					$oUser = RestUtils::FindObjectFromKey('User', $oJson->user_id);
				}
				catch(Exception $e) {
					throw new Exception('user_id: '.$e->getMessage(), $e->getCode());
				}
				$iUserId = $oUser->GetKey();
				$sOnBehalfOf = $oUser->GetFriendlyName();
			}
			else {
				$iUserId = $oJson->user_id;
				$sOnBehalfOf = $oJson->user_login;
			}
		}
		else {
			$iUserId = UserRights::GetUserId();
			$sOnBehalfOf = UserRights::GetUserFriendlyName();
		}

		if(isset($oJson->date)) {
			$oDate = new DateTime($oJson->date);
			$iDate = (int)$oDate->format('U');
		}
		else {
			$iDate = time();
		}
		// The default is HTML
		$sFormat = $oJson->format ?? static::ENUM_FORMAT_HTML;

		$sText = isset($oJson->message) ? $oJson->message : '';
		if($sFormat == static::ENUM_FORMAT_HTML) {
			$sText = HTMLSanitizer::Sanitize($sText);
		}

		$sDate = date(AttributeDateTime::GetInternalFormat(), $iDate);
		$this->m_aPending[] = static::MakeEntry($sDate, $sOnBehalfOf, $iUserId, $sFormat, $sText, null);
		$this->m_bModified = true;
	}

	/**
	 * Sets metadata (stored as JSON) on the latest entry added since the last save.
	 *
	 * @param array $aExtra
	 *
	 * @return bool False when there is no entry to attach the metadata to.
	 */
	public function SetLatestEntryExtra(array $aExtra): bool {
		$iLast = count($this->m_aPending) - 1;
		if($iLast < 0) {
			return false;
		}
		$this->m_aPending[$iLast]['extra'] = $aExtra;

		return true;
	}

	public function GetModifiedEntry($sFormat = self::ENUM_FORMAT_TEXT) {
		$sModifiedEntry = '';
		if($this->m_bModified) {
			$sModifiedEntry = $this->GetLatestEntry($sFormat);
		}

		return $sModifiedEntry;
	}

	/**
	 * Get the latest entry from the log
	 *
	 * @param string The expected output format text|html
	 *
	 * @return string
	 */
	public function GetLatestEntry($sFormat = self::ENUM_FORMAT_TEXT) {
		$aLastEntry = $this->GetLatestEntryData();
		if($aLastEntry === null || $aLastEntry['date'] === null) {
			return '';
		}

		$sRes = '';
		$sRaw = $aLastEntry['message'];
		switch($sFormat) {
			case static::ENUM_FORMAT_TEXT:
				$sRes = ($aLastEntry['format'] === static::ENUM_FORMAT_TEXT) ? $sRaw : utils::HtmlToText($sRaw);
				break;

			case static::ENUM_FORMAT_HTML:
				$sRes = ($aLastEntry['format'] === static::ENUM_FORMAT_TEXT) ? utils::TextToHtml($sRaw) : InlineImage::FixUrls($sRaw);
				break;
		}

		return $sRes;
	}

	/**
	 * @return array|null The latest entry, loading only that one when nothing was added since the last save.
	 */
	public function GetLatestEntryData(): ?array {
		$iPending = count($this->m_aPending);
		if($iPending > 0) {
			return $this->m_aPending[$iPending - 1];
		}
		if($this->m_bLoaded) {
			$iLoaded = count($this->m_aEntries);

			return ($iLoaded > 0) ? $this->m_aEntries[$iLoaded - 1] : null;
		}
		$aPage = $this->GetSavedEntriesPage(1);

		return $aPage[0] ?? null;
	}

	/**
	 * Get the index of the latest entry from the log
	 *
	 * @return integer Zero based, oldest first.
	 */
	public function GetLatestEntryIndex() {
		return $this->GetEntryCount() - 1;
	}

	/**
	 * Gives the id of the latest saved entry.
	 *
	 * @return int|null
	 */
	public function GetLatestEntryId(): ?int {
		for($i = count($this->m_aPending) - 1; $i >= 0; $i--) {
			if($this->m_aPending[$i]['id'] !== null) {
				return $this->m_aPending[$i]['id'];
			}
		}
		$aEntries = $this->m_bLoaded ? $this->m_aEntries : $this->GetSavedEntriesPage(1);
		if(count($aEntries) === 0) {
			return null;
		}

		return end($aEntries)['id'] ?? null;
	}

	/**
	 * Get the text string corresponding to the given entry in the log (zero based index, older entries first)
	 *
	 * @param integer $iIndex
	 *
	 * @return string The text of the entry
	 */
	public function GetEntryAt($iIndex) {
		$aEntries = $this->GetAllEntries();

		return InlineImage::FixUrls($aEntries[$iIndex]['message']);
	}

	/**
	 * Gives the entry at the given position (zero based, older entries first).
	 *
	 * @param int $iIndex
	 *
	 * @return array|null
	 */
	public function GetEntryDataAt(int $iIndex): ?array {
		return $this->GetAllEntries()[$iIndex] ?? null;
	}

	/**
	 * Gives a copy of the log, with the same entries, that is not saved yet and not bound to a host object.
	 * Used when an object is cloned: the copy is written with the clone.
	 *
	 * @return \ormCaseLog
	 */
	public function CopyAsNew(): ormCaseLog {
		$oCopy = new ormCaseLog();
		foreach($this->GetAllEntries() as $aEntry) {
			// - The copy is a new record: it has its own id, and is not linked to the change that created the original.
			$aEntry['id'] = null;
			$aEntry['change_id'] = null;
			$aEntry['origin'] = null;
			$oCopy->m_aPending[] = $aEntry;
		}

		return $oCopy;
	}

	/**
	 * Saves the entries added since the last save. Called when the host object is written, inside its transaction.
	 *
	 * @param \DBObject $oHostObject The host object, already saved (it has a key).
	 * @param string $sAttCode
	 *
	 * @return int[] Ids of the records created, in the order of the entries.
	 * @throws \CoreException
	 */
	public function DBWrite(DBObject $oHostObject, string $sAttCode): array {
		$this->BindTo(get_class($oHostObject), (int)$oHostObject->GetKey(), $sAttCode);
		$aIds = [];
		if(!$this->m_bReplaceAll && count($this->m_aPending) === 0) {
			return $aIds;
		}

		if($this->m_bReplaceAll) {
			static::DeleteForHost($this->m_sHostClass, $this->m_iHostId, $this->m_sAttCode);
			$this->m_aEntries = [];
			$this->m_iSavedCount = 0;
			$this->m_bLoaded = true;
			$this->m_bReplaceAll = false;
		}
		else {
			// - Make sure the saved entries are known before adding the new ones.
			$this->LoadSavedEntries();
		}

		$oChange = CMDBObject::GetCurrentChange();
		if($oChange->IsNew()) {
			// - The change is only persisted when the first change operation is recorded; the entries reference it.
			$oChange->DBWrite();
		}
		foreach($this->m_aPending as $aEntry) {
			$oRecord = MetaModel::NewObject('CaseLogEntry');
			$oRecord->Set('host_class', $this->m_sHostClass);
			$oRecord->Set('host_id', $this->m_iHostId);
			$oRecord->Set('attcode', $this->m_sAttCode);
			$oRecord->Set('date', $aEntry['date']);
			$oRecord->Set('user_id', $aEntry['user_id'] ?? 0);
			$oRecord->Set('user_name', $aEntry['user_name']);
			$oRecord->Set('on_behalf_of', $aEntry['on_behalf_of']);
			$oRecord->Set('format', $aEntry['format']);
			$oRecord->Set('message', $aEntry['message']);
			$oRecord->Set('extra', CaseLogEntry::EncodeExtra($aEntry['extra']));
			if($oChange !== null) {
				$oRecord->Set('change_id', $oChange->GetKey());
				$oRecord->Set('origin', $oChange->Get('origin'));
			}
			$iId = (int)$oRecord->DBInsertNoReload();
			$aEntry['id'] = $iId;
			$aEntry['change_id'] = $oChange?->GetKey();
			$aEntry['origin'] = $oChange?->Get('origin');
			$this->m_aEntries[] = $aEntry;
			$aIds[] = $iId;
		}
		$this->m_aPending = [];
		$this->m_bModified = false;

		return $aIds;
	}

	/**
	 * Deletes the saved entries of a case log attribute of a host object.
	 *
	 * @param string $sHostClass
	 * @param int $iHostId
	 * @param string|null $sAttCode All the case log attributes of the host when null.
	 *
	 * @return int Number of entries deleted.
	 */
	public static function DeleteForHost(string $sHostClass, int $iHostId, ?string $sAttCode = null): int {
		if($iHostId <= 0) {
			return 0;
		}
		$oSearch = new DBObjectSearch('CaseLogEntry');
		$oSearch->AddCondition('host_class', $sHostClass);
		$oSearch->AddCondition('host_id', $iHostId);
		if($sAttCode !== null) {
			$oSearch->AddCondition('attcode', $sAttCode);
		}
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch);
		$iCount = 0;
		while($oRecord = $oSet->Fetch()) {
			$oRecord->DBDelete();
			$iCount++;
		}

		return $iCount;
	}

	/**
	 * Builds an entry array.
	 *
	 * @param string|null $sDate
	 * @param string $sUserName
	 * @param int|null $iUserId
	 * @param string $sFormat
	 * @param string $sMessage
	 * @param string|null $sOnBehalfOf
	 * @param int|null $iId
	 *
	 * @return array
	 */
	public static function MakeEntry(?string $sDate, string $sUserName, $iUserId, string $sFormat, string $sMessage, ?string $sOnBehalfOf = null, ?int $iId = null): array {
		return [
			'id' => $iId,
			'date' => $sDate,
			'user_name' => $sUserName,
			'user_id' => $iUserId,
			'on_behalf_of' => $sOnBehalfOf,
			'format' => $sFormat,
			'message' => $sMessage,
			'change_id' => null,
			'origin' => null,
			'extra' => [],
		];
	}

	/**
	 * @param \CaseLogEntry $oRecord
	 *
	 * @return array Entry array.
	 */
	public static function MakeEntryFromObject(DBObject $oRecord): array {
		$iUserId = (int)$oRecord->Get('user_id');
		$sDate = (string)$oRecord->Get('date');
		$aEntry = static::MakeEntry(
			($sDate === '' || str_starts_with($sDate, '0000')) ? null : $sDate,
			(string)$oRecord->Get('user_name'),
			($iUserId > 0) ? $iUserId : null,
			$oRecord->Get('format'),
			(string)$oRecord->Get('message'),
			$oRecord->Get('on_behalf_of'),
			(int)$oRecord->GetKey()
		);
		$iChangeId = (int)$oRecord->Get('change_id');
		$aEntry['change_id'] = ($iChangeId > 0) ? $iChangeId : null;
		$aEntry['origin'] = $oRecord->Get('origin');
		$aEntry['extra'] = $oRecord->GetExtra();

		return $aEntry;
	}

	/**
	 * @param array $aEntries
	 *
	 * @return bool True when at least one entry has the structure (date, author) of an entry created in a case log.
	 */
	protected function HasStructuredEntries(array $aEntries): bool {
		foreach($aEntries as $aEntry) {
			if($aEntry['date'] !== null) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string|null $sDate Internal format.
	 * @param string $sFormat
	 *
	 * @return string
	 */
	protected static function FormatDate(?string $sDate, string $sFormat): string {
		if($sDate === null) {
			return '';
		}

		return date($sFormat, strtotime($sDate));
	}

	/**
	 * @param string $sDateTime
	 *
	 * @return string Date in the internal format, now when empty or not understood.
	 */
	protected static function NormalizeDate(string $sDateTime): string {
		if($sDateTime !== '') {
			$iTimestamp = strtotime($sDateTime);
			if(is_int($iTimestamp)) {
				return date(AttributeDateTime::GetInternalFormat(), $iTimestamp);
			}
		}

		return date(AttributeDateTime::GetInternalFormat());
	}

	/**
	 * @return \DBObjectSearch Search of the saved entries of the bound case log.
	 */
	protected function MakeSavedEntriesSearch(): DBObjectSearch {
		$oSearch = new DBObjectSearch('CaseLogEntry');
		$oSearch->AddCondition('host_class', $this->m_sHostClass);
		$oSearch->AddCondition('host_id', $this->m_iHostId);
		$oSearch->AddCondition('attcode', $this->m_sAttCode);
		// - Permissions are those of the host object, which has been read before.
		$oSearch->AllowAllData();

		return $oSearch;
	}

	/**
	 * @return int Number of saved entries, without reading them.
	 */
	protected function CountSavedEntries(): int {
		if($this->m_iHostId <= 0 || $this->m_bReplaceAll) {
			return 0;
		}
		$oSet = new DBObjectSet($this->MakeSavedEntriesSearch());

		return $oSet->Count();
	}

	/**
	 * Reads the saved entries, once.
	 */
	protected function LoadSavedEntries(): void {
		if($this->m_bLoaded) {
			return;
		}
		$this->m_bLoaded = true;
		$this->m_aEntries = [];
		if($this->m_iHostId <= 0 || $this->m_bReplaceAll) {
			$this->m_iSavedCount = 0;

			return;
		}
		$oSet = new DBObjectSet($this->MakeSavedEntriesSearch(), ['id' => true]);
		while($oRecord = $oSet->Fetch()) {
			$this->m_aEntries[] = static::MakeEntryFromObject($oRecord);
		}
		$this->m_iSavedCount = count($this->m_aEntries);
	}
}

/**
 * Reads the legacy storage format of a case log: one text with all the entries (latest first, each one preceded by a separator)
 * and an index telling the position and length of each entry.
 *
 * Used by the migration of existing data and to build a value from a legacy string.
 *
 * @since 3.2.4
 */
class ormCaseLogLegacyReader {

	/**
	 * Converts a legacy log into entries.
	 *
	 * @param string $sLog Text of the whole log.
	 * @param array $aIndex Index of the log.
	 *
	 * @return array Entries (see ormCaseLog), oldest first. The text left over after the indexed entries comes first and has no date.
	 */
	public static function Parse(string $sLog, array $aIndex): array {
		$aEntries = [];
		$iPos = 0;
		for($iIndex = count($aIndex) - 1; $iIndex >= 0; $iIndex--) {
			$aItem = $aIndex[$iIndex];
			$iPos += $aItem['separator_length'];
			$sText = substr($sLog, $iPos, $aItem['text_length']);
			$iPos += $aItem['text_length'];

			$sFormat = $aItem['format'] ?? ormCaseLog::ENUM_FORMAT_TEXT;
			$aEntries[] = ormCaseLog::MakeEntry(static::ReadDate($aItem['date'] ?? null), (string)($aItem['user_name'] ?? ''), $aItem['user_id'] ?? null, $sFormat, $sText);
		}

		// Process the case of an eventual remainder (quick migration of AttributeText fields)
		if($iPos < (utils::StrLen($sLog) - 1)) {
			$aEntries[] = ormCaseLog::MakeEntry(null, '', 0, ormCaseLog::ENUM_FORMAT_TEXT, substr($sLog, $iPos));
		}

		// - Entries were read from the latest to the oldest.
		return array_reverse($aEntries);
	}

	/**
	 * Checks that the index describes the text exactly.
	 *
	 * @param string $sLog
	 * @param array $aIndex
	 *
	 * @return bool False when the lengths of the entries do not add up to the length of the text.
	 */
	public static function IsConsistent(string $sLog, array $aIndex): bool {
		$iTotal = 0;
		foreach($aIndex as $aItem) {
			if(!isset($aItem['separator_length'], $aItem['text_length'])) {
				return false;
			}
			$iTotal += $aItem['separator_length'] + $aItem['text_length'];
		}

		return $iTotal <= strlen($sLog);
	}

	/**
	 * @param mixed $mDate Unix timestamp, DateTime object or null.
	 *
	 * @return string|null Date in the internal format, null if unknown.
	 */
	protected static function ReadDate($mDate): ?string {
		if(is_int($mDate)) {
			return date(AttributeDateTime::GetInternalFormat(), $mDate);
		}
		if($mDate instanceof DateTimeInterface) {
			return $mDate->format(AttributeDateTime::GetInternalFormat());
		}

		if(is_object($mDate)) {
			// - Object that cannot be restored (legacy format of PHP before 5.3): date unknown, kept as the epoch to stay an entry with a date.
			return date(AttributeDateTime::GetInternalFormat(), 0);
		}

		return ((string)$mDate === '') ? null : (string)$mDate;
	}
}
