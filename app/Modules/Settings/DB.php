<?php

namespace App\Modules\Settings;

use App\Models\SettingsSection;

class DB {

	/**
	 * fetchAllSettings function
	 *
	 * @param integer $company_id
	 * @return array
	 */
	public function fetchAllSettings(int $company_id) : array {
		return SettingsSection::where('company_id', '=', $company_id)->get()->toArray();
	}

	/**
	 * upsert function
	 *
	 * @param integer $company_id
	 * @param string $type
	 * @param array $data
	 * @return boolean
	 */
	public function upsert(int $company_id, string $type, array $data) : bool {

		$record = [
			[
				'company_id'	=>	$company_id,
				'type'			=>	$type,
				'settings_json'	=>	json_encode($data)
			]
		];

		$affected = SettingsSection::upsert($record, ['company_id', 'type'], ['settings_json']);
		
		return $affected > 0;

	}

}