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

use Combodo\iTop\Core\CMDBChange\CMDBChangeOrigin;

/**
 * One entry of a case log, stored as one database record.
 *
 * This class is internal: it has no rights of its own (no "grant_by_profile" category).
 * Entries are only read and written on behalf of their host object, which is responsible
 * for the permission checks (host object scope and attribute level rights).
 *
 * @package     iTopORM
 * @since 3.2.4
 */
class CaseLogEntry extends DBObject {

	/** @var string Plain text entry. */
	public const ENUM_FORMAT_TEXT = 'text';
	/** @var string HTML entry. */
	public const ENUM_FORMAT_HTML = 'html';

	/**
	 * @inheritDoc
	 */
	public static function Init() {
		$aParams = [
			// - No "grant_by_profile": entries follow the rights of the host object.
			'category' => 'core/cmdb',
			'key_type' => 'autoincrement',
			'name_attcode' => 'date',
			'state_attcode' => '',
			'reconc_keys' => [],
			'db_table' => 'priv_caselog_entry',
			'db_key_field' => 'id',
			'db_finalclass_field' => '',
			// - The host id comes first (most selective, 4 bytes); class name and attribute code are indexed with a short prefix only.
			// - The attribute code is part of the index so that reading one log does not read the rows of the other logs of the host.
			'indexes' => [
				['host_id', 'host_class', 'attcode'],
			],
		];
		MetaModel::Init_Params($aParams);

		MetaModel::Init_AddAttribute(new AttributeCaseLogHostClass('host_class', ['allowed_values' => null, 'sql' => 'host_class', 'default_value' => '', 'is_null_allowed' => false, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeInteger('host_id', ['allowed_values' => null, 'sql' => 'host_id', 'default_value' => 0, 'is_null_allowed' => false, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeCaseLogAttCode('attcode', ['allowed_values' => null, 'sql' => 'attcode', 'default_value' => '', 'is_null_allowed' => false, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeDateTime('date', ['allowed_values' => null, 'sql' => 'date', 'default_value' => null, 'is_null_allowed' => true, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeExternalKey('user_id', ['allowed_values' => null, 'sql' => 'user_id', 'targetclass' => 'User', 'is_null_allowed' => true, 'on_target_delete' => DEL_MANUAL, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeString('user_name', ['allowed_values' => null, 'sql' => 'user_name', 'default_value' => '', 'is_null_allowed' => true, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeString('on_behalf_of', ['allowed_values' => null, 'sql' => 'on_behalf_of', 'default_value' => null, 'is_null_allowed' => true, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeEnum('format', ['allowed_values' => new ValueSetEnum(implode(',', [self::ENUM_FORMAT_TEXT, self::ENUM_FORMAT_HTML])), 'sql' => 'format', 'default_value' => self::ENUM_FORMAT_HTML, 'is_null_allowed' => false, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeLongText('message', ['allowed_values' => null, 'sql' => 'message', 'default_value' => '', 'is_null_allowed' => true, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeExternalKey('change_id', ['allowed_values' => null, 'sql' => 'change_id', 'targetclass' => 'CMDBChange', 'is_null_allowed' => true, 'on_target_delete' => DEL_MANUAL, 'depends_on' => []]));
		MetaModel::Init_AddAttribute(new AttributeEnum('origin', ['allowed_values' => new ValueSetEnum(implode(',', [CMDBChangeOrigin::INTERACTIVE, CMDBChangeOrigin::CSV_INTERACTIVE, CMDBChangeOrigin::CSV_IMPORT, CMDBChangeOrigin::WEBSERVICE_SOAP, CMDBChangeOrigin::WEBSERVICE_REST, CMDBChangeOrigin::SYNCHRO_DATA_SOURCE, CMDBChangeOrigin::EMAIL_PROCESSING, CMDBChangeOrigin::CUSTOM_EXTENSION])), 'sql' => 'origin', 'default_value' => CMDBChangeOrigin::INTERACTIVE, 'is_null_allowed' => true, 'depends_on' => []]));
		// - JSON object holding metadata of extensions (for example the message id of a processed email).
		MetaModel::Init_AddAttribute(new AttributeLongText('extra', ['allowed_values' => null, 'sql' => 'extra', 'default_value' => null, 'is_null_allowed' => true, 'depends_on' => []]));

		MetaModel::Init_SetZListItems('details', ['host_class', 'host_id', 'attcode', 'date', 'user_name', 'format', 'message']);
		MetaModel::Init_SetZListItems('list', ['host_class', 'host_id', 'attcode', 'date', 'user_name']);
	}

	/**
	 * Builds the metadata (JSON) stored in the "extra" column.
	 *
	 * @param array $aExtra
	 *
	 * @return string|null Null when there is nothing to store.
	 */
	public static function EncodeExtra(array $aExtra): ?string {
		if(count($aExtra) === 0) {
			return null;
		}

		return json_encode($aExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	/**
	 * Reads the metadata stored in the "extra" column.
	 *
	 * @return array
	 */
	public function GetExtra(): array {
		$sExtra = (string)$this->Get('extra');
		if($sExtra === '') {
			return [];
		}
		$aExtra = json_decode($sExtra, true);

		return is_array($aExtra) ? $aExtra : [];
	}
}

/**
 * Class name of the host object of a case log entry.
 *
 * Only a short prefix of the class name is indexed. Class names are filtered again on the row,
 * so the prefix only has to separate the few classes that can share the same host id.
 *
 * @package     iTopORM
 * @since 3.2.4
 */
class AttributeCaseLogHostClass extends AttributeString {

	public const INDEX_LENGTH = 24;
}

/**
 * Attribute code of the case log an entry belongs to.
 *
 * Only a short prefix is indexed, the full value is compared on the row.
 *
 * @package     iTopORM
 * @since 3.2.4
 */
class AttributeCaseLogAttCode extends AttributeString {

	public const INDEX_LENGTH = 24;
}
