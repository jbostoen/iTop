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
 * Condition "one of the entries of these case logs contains the needle" on the objects of a search.
 *
 * It is rendered as a sub query on the entries table, correlated with the key of the host object.
 * It is only ever evaluated as part of the search of the host class, which is restricted to what the
 * user may see: a host object that is not visible cannot match, and its entries are never reached.
 *
 * @since 3.2.4
 */
class CaseLogMatchExpression extends Expression {

	/** @var string[] Host classes (the searched class and its child classes). */
	protected $m_aHostClasses;
	/** @var string[] Codes of the case log attributes searched. */
	protected $m_aAttCodes;
	/** @var \Expression Key of the host object. */
	protected $m_oKeyExpression;
	/** @var \Expression Pattern, with the wildcards. */
	protected $m_oPatternExpression;

	/**
	 * @param string[] $aHostClasses
	 * @param string[] $aAttCodes
	 * @param \Expression $oKeyExpression
	 * @param \Expression $oPatternExpression
	 */
	public function __construct(array $aHostClasses, array $aAttCodes, Expression $oKeyExpression, Expression $oPatternExpression) {
		$this->m_aHostClasses = $aHostClasses;
		$this->m_aAttCodes = $aAttCodes;
		$this->m_oKeyExpression = $oKeyExpression;
		$this->m_oPatternExpression = $oPatternExpression;
	}

	public function IsTrue() {
		return false;
	}

	public function RenderExpression($bForSQL = false, &$aArgs = null, $bRetrofitParams = false) {
		if(!$bForSQL) {
			return 'CASELOG_MATCH('.implode(',', $this->m_aAttCodes).')';
		}

		$sKey = $this->m_oKeyExpression->RenderExpression($bForSQL, $aArgs, $bRetrofitParams);
		$sPattern = $this->m_oPatternExpression->RenderExpression($bForSQL, $aArgs, $bRetrofitParams);
		$sClasses = implode(', ', CMDBSource::Quote($this->m_aHostClasses, true));
		$sAttCodes = implode(', ', CMDBSource::Quote($this->m_aAttCodes, true));

		return "EXISTS (SELECT 1 FROM `".MetaModel::DBGetTable('CaseLogEntry')."` AS `caselog_match` WHERE `caselog_match`.`host_class` IN ($sClasses) AND `caselog_match`.`host_id` = $sKey AND `caselog_match`.`attcode` IN ($sAttCodes) AND `caselog_match`.`message` LIKE $sPattern)";
	}

	public function Evaluate(array $aArgs) {
		throw new CoreException('A case log condition cannot be evaluated outside of the database');
	}

	public function ToJSON(&$aArgs = null, $bRetrofitParams = false) {
		return [
			'type' => static::OPERATOR_FUNCTION,
			'operator' => 'caselog_match',
			'fields' => $this->m_aAttCodes,
		];
	}

	public function Browse(Closure $callback) {
		$callback($this);
		$this->m_oKeyExpression->Browse($callback);
		$this->m_oPatternExpression->Browse($callback);
	}

	public function ApplyParameters($aArgs) {
		$this->m_oPatternExpression->ApplyParameters($aArgs);
	}

	public function GetUnresolvedFields($sAlias, &$aUnresolved) {
		$this->m_oKeyExpression->GetUnresolvedFields($sAlias, $aUnresolved);
		$this->m_oPatternExpression->GetUnresolvedFields($sAlias, $aUnresolved);
	}

	public function Translate($aTranslationData, $bMatchAll = true, $bMarkFieldsAsResolved = true) {
		return new CaseLogMatchExpression(
			$this->m_aHostClasses,
			$this->m_aAttCodes,
			$this->m_oKeyExpression->Translate($aTranslationData, $bMatchAll, $bMarkFieldsAsResolved),
			$this->m_oPatternExpression->Translate($aTranslationData, $bMatchAll, $bMarkFieldsAsResolved)
		);
	}

	public function ListRequiredFields() {
		return array_merge($this->m_oKeyExpression->ListRequiredFields(), $this->m_oPatternExpression->ListRequiredFields());
	}

	public function CollectUsedParents(&$aTable) {
		$this->m_oKeyExpression->CollectUsedParents($aTable);
		$this->m_oPatternExpression->CollectUsedParents($aTable);
	}

	public function ListConstantFields() {
		return [];
	}

	public function ListParameters() {
		return $this->m_oPatternExpression->ListParameters();
	}

	public function RenameParam($sOldName, $sNewName) {
		$this->m_oPatternExpression = $this->m_oPatternExpression->RenameParam($sOldName, $sNewName);

		return $this;
	}

	public function RenameAlias($sOldName, $sNewName) {
		$this->m_oKeyExpression->RenameAlias($sOldName, $sNewName);
		$this->m_oPatternExpression->RenameAlias($sOldName, $sNewName);
	}
}

/**
 * Helpers for the search in case logs.
 *
 * @since 3.2.4
 */
class CaseLogSearchHelper {

	/**
	 * Gives the case log attributes of a class the current user may read.
	 *
	 * @param string $sClass
	 *
	 * @return string[]
	 */
	public static function GetReadableCaseLogs(string $sClass): array {
		$aAttCodes = [];
		foreach(MetaModel::GetCaseLogs($sClass) as $sAttCode) {
			if(UserRights::IsActionAllowedOnAttribute($sClass, $sAttCode, UR_ACTION_READ) == UR_ALLOWED_YES) {
				$aAttCodes[] = $sAttCode;
			}
		}

		return $aAttCodes;
	}

	/**
	 * Builds the pattern of a "contains" condition. The characters that are wildcards for LIKE are escaped.
	 *
	 * @param string $sNeedle
	 *
	 * @return string
	 */
	public static function MakeLikePattern(string $sNeedle): string {
		return '%'.str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $sNeedle).'%';
	}

	/**
	 * Finds, for objects the user can already see, the case log entries that contain one of the needles.
	 *
	 * The host objects are re-read with the permissions of the user: an object that cannot be read gives no hit.
	 * Attributes that cannot be read are not searched.
	 *
	 * @param string $sClass Final class of the host objects.
	 * @param int[] $aHostIds Keys of the host objects (result of a search that was restricted to what the user may see).
	 * @param string[] $aNeedles
	 * @param int $iMaxPerHost
	 *
	 * @return array Host id => list of arrays (entry, attcode, host) : ['entry' => entry array, 'attcode' => string, 'host' => DBObject].
	 */
	public static function FindHits(string $sClass, array $aHostIds, array $aNeedles, int $iMaxPerHost = 3): array {
		$aHits = [];
		$aAttCodes = static::GetReadableCaseLogs($sClass);
		$aNeedles = array_values(array_filter($aNeedles, static fn($s) => $s !== ''));
		if(count($aAttCodes) === 0 || count($aHostIds) === 0 || count($aNeedles) === 0) {
			return $aHits;
		}

		$aParams = ['host_class' => $sClass, 'host_ids' => array_map('intval', $aHostIds), 'attcodes' => $aAttCodes];
		$aConditions = [];
		foreach($aNeedles as $i => $sNeedle) {
			$aConditions[] = "message LIKE :needle$i";
			$aParams["needle$i"] = static::MakeLikePattern($sNeedle);
		}
		$sOQL = 'SELECT CaseLogEntry WHERE host_class = :host_class AND host_id IN (:host_ids) AND attcode IN (:attcodes) AND ('.implode(' OR ', $aConditions).')';
		$oSearch = DBObjectSearch::FromOQL($sOQL);
		// - Permissions are those of the host objects, checked below.
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch, ['id' => false], $aParams);
		$oSet->SetLimit(max(200, count($aHostIds) * $iMaxPerHost));

		$aHosts = [];
		while($oRecord = $oSet->Fetch()) {
			$iHostId = (int)$oRecord->Get('host_id');
			if(isset($aHits[$iHostId]) && count($aHits[$iHostId]) >= $iMaxPerHost) {
				continue;
			}
			if(!array_key_exists($iHostId, $aHosts)) {
				// - Read with the permissions of the user (null if the object is not visible).
				$aHosts[$iHostId] = MetaModel::GetObject($sClass, $iHostId, false);
			}
			if($aHosts[$iHostId] === null) {
				continue;
			}
			$aHits[$iHostId][] = [
				'entry' => ormCaseLog::MakeEntryFromObject($oRecord),
				'attcode' => $oRecord->Get('attcode'),
				'host' => $aHosts[$iHostId],
			];
		}

		return $aHits;
	}

	/**
	 * Builds the block shown in the results of the global search: the entries of case logs that contain the searched text,
	 * grouped by object. Only objects given (and readable by the user) are considered.
	 *
	 * @param string $sClass Final class of the host objects.
	 * @param int[] $aHostIds Keys of the objects found by the search.
	 * @param string[] $aNeedles Searched words.
	 *
	 * @return string HTML, empty when there is no match in a case log.
	 */
	public static function RenderHits(string $sClass, array $aHostIds, array $aNeedles): string {
		$aHits = static::FindHits($sClass, $aHostIds, $aNeedles);
		if(count($aHits) === 0) {
			return '';
		}

		$sHtml = '<div class="ibo-global-search--caselog-hits">';
		$sHtml .= '<h3 class="ibo-global-search--caselog-hits--title">'.utils::EscapeHtml(Dict::S('UI:Search:CaseLogHits')).'</h3>';
		$sHtml .= '<ul class="ibo-global-search--caselog-hits--list">';
		foreach($aHits as $aHostHits) {
			$oHost = $aHostHits[0]['host'];
			$sHtml .= '<li class="ibo-global-search--caselog-hits--host">'.$oHost->GetHyperlink();
			$sHtml .= '<ul>';
			foreach($aHostHits as $aHit) {
				$aEntry = $aHit['entry'];
				$sDate = ($aEntry['date'] === null) ? '' : date((string)AttributeDateTime::GetFormat(), strtotime($aEntry['date']));
				$sLabel = MetaModel::GetLabel($sClass, $aHit['attcode']);
				$sHtml .= '<li class="ibo-global-search--caselog-hits--entry">';
				$sHtml .= '<span class="ibo-global-search--caselog-hits--meta">'.utils::EscapeHtml(trim("$sLabel - $sDate - ".$aEntry['user_name'], ' -')).'</span> ';
				$sHtml .= '<span class="ibo-global-search--caselog-hits--excerpt">'.static::MakeExcerpt($aEntry, $aNeedles).'</span>';
				$sHtml .= '</li>';
			}
			$sHtml .= '</ul></li>';
		}
		$sHtml .= '</ul></div>';

		return $sHtml;
	}

	/**
	 * Builds a short HTML excerpt of an entry around the first needle found, the needles being highlighted.
	 *
	 * @param array $aEntry Entry array of ormCaseLog.
	 * @param string[] $aNeedles
	 * @param int $iContext Number of characters kept on each side of the match.
	 *
	 * @return string HTML, safe: the text is escaped before the highlighting.
	 */
	public static function MakeExcerpt(array $aEntry, array $aNeedles, int $iContext = 80): string {
		$sText = ($aEntry['format'] === ormCaseLog::ENUM_FORMAT_HTML) ? utils::HtmlToText((string)$aEntry['message']) : (string)$aEntry['message'];
		$sText = trim(preg_replace('/\s+/u', ' ', $sText) ?? $sText);

		$iFirst = null;
		foreach($aNeedles as $sNeedle) {
			if($sNeedle === '') {
				continue;
			}
			$iPos = mb_stripos($sText, $sNeedle);
			if(is_int($iPos) && ($iFirst === null || $iPos < $iFirst)) {
				$iFirst = $iPos;
			}
		}
		$iStart = max(0, ($iFirst ?? 0) - $iContext);
		$sExcerpt = mb_substr($sText, $iStart, 2 * $iContext + 40);

		// - Text is cut around the needles before escaping, so that entities are never split by the highlighting.
		$aQuoted = [];
		foreach($aNeedles as $sNeedle) {
			if($sNeedle !== '') {
				$aQuoted[] = preg_quote($sNeedle, '/');
			}
		}
		$aParts = (count($aQuoted) > 0) ? preg_split('/('.implode('|', $aQuoted).')/iu', $sExcerpt, -1, PREG_SPLIT_DELIM_CAPTURE) : [$sExcerpt];
		$sHtml = '';
		foreach($aParts as $i => $sPart) {
			$sHtml .= ($i % 2 === 1) ? '<mark>'.utils::EscapeHtml($sPart).'</mark>' : utils::EscapeHtml($sPart);
		}
		if($iStart > 0) {
			$sHtml = '&hellip; '.$sHtml;
		}
		if(mb_strlen($sText) > $iStart + mb_strlen($sExcerpt)) {
			$sHtml .= ' &hellip;';
		}

		return $sHtml;
	}
}
