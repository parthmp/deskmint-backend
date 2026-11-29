<?php

namespace App\Helpers;

use App\Enums\Refunds\RefundStatus;
use App\Models\Company;
use App\Models\Country;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use DateTime;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Response;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

	class General{

		public static function generateRandomString(int $length = 15): string {
			$characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ1234567890';
			$charactersLength = strlen($characters);
			$randomString = '';

			for ($i = 0; $i < $length; $i++) {
				$index = random_int(0, $charactersLength - 1);
				$randomString .= $characters[$index];
			}

			return $randomString;

		}

		/**
		 * wentWrong function
		 *
		 * @param Exception|null $e
		 * @return Response
		 */
		public static function wentWrong(?Exception $e = null) : Response {

			if($e){
				Log::build([
					'driver' => 'single',
					'path' => storage_path('logs/exceptions-caught.log'),
				])->error($e->getMessage(), ['exception' => $e]);
			}
			

			return response(['message' 	=> 	'Something went wrong', 'validity'	=>	'something_went_wrong'], config('global.error_code'));
		}

		public static function generateSearchDateText($datetime){

			$date = $datetime instanceof Carbon ? $datetime : Carbon::parse($datetime);
			
			$components = [
				'year' => $date->year,
				'year_short' => substr($date->year, 2),
				'month' => $date->month,
				'month_padded' => sprintf('%02d', $date->month),
				'month_short' => strtolower($date->format('M')),
				'month_full' => strtolower($date->format('F')),
				'day' => $date->day,
				'day_padded' => sprintf('%02d', $date->day),
				'day_ordinal' => strtolower($date->format('jS')),
				'hour' => $date->format('H'),
				'minute' => $date->format('i'),
				'second' => $date->format('s'),
			];
			
			$combinations = [];
			
			$combinations = array_merge($combinations, [
				$components['year'],
				$components['year_short'],
				$components['month'],
				$components['month_padded'],
				$components['month_short'],
				$components['month_full'],
				$components['day'],
				$components['day_padded'],
				$components['day_ordinal'],
			]);
			
			$combinations = array_merge($combinations, self::generateMonthDayCombinations($components));
			
			$combinations = array_merge($combinations, self::generateDateFormatCombinations($components));
			
			$combinations = array_merge($combinations, [
				"{$components['hour']}:{$components['minute']}",
				"{$components['hour']}:{$components['minute']}:{$components['second']}",
			]);

			$combinations = array_merge($combinations, [
				"{$components['day']}-{$components['month_short']}-{$components['year']} {$components['hour']}:{$components['minute']}:{$components['second']}",
				"{$components['day']}-{$components['month_short']}-{$components['year']} {$components['hour']}:{$components['minute']}",
				"{$components['day']}-{$components['month_short']}-{$components['year']} {$components['hour']}",
				"{$components['day']}-{$components['month_short']}-{$components['year']}",
				"{$components['day']}-{$components['month_short']}",
				"{$components['day_ordinal']}-{$components['month_short']}-{$components['year']} {$components['hour']}:{$components['minute']}:{$components['second']}",
				"{$components['day_ordinal']}-{$components['month_short']}-{$components['year']} {$components['hour']}:{$components['minute']}",
				"{$components['day_ordinal']}-{$components['month_short']}-{$components['year']} {$components['hour']}",
				"{$components['day_ordinal']}-{$components['month_short']}-{$components['year']}",
				"{$components['day_ordinal']}-{$components['month_short']}",
			]);
			
			$combinations = array_merge($combinations, [
				"{$components['month_short']} {$components['year']}",
				"{$components['month_full']} {$components['year']}",
			]);
			
			return strtolower(implode(' ', array_unique($combinations)));

		}

		private static function generateMonthDayCombinations($components){

			$combinations = [];

			$day_formats = [$components['day'], $components['day_padded'], $components['day_ordinal']];
			$month_formats = [$components['month_short'], $components['month_full']];
			
			foreach ($day_formats as $day) {
				foreach ($month_formats as $month) {
					$combinations[] = "{$day} {$month}";
					$combinations[] = "{$month} {$day}";
					$combinations[] = "{$day} {$month} {$components['year']}";
					if($day !== $components['day_ordinal']){
						$combinations[] = "{$month} {$day} {$components['year']}";
					}
				}
			}
			
			return $combinations;
		}

		private static function generateDateFormatCombinations($components){

			$combinations = [];
			
			$day_formats = [$components['day'], $components['day_padded']];
			$month_formats = [$components['month'], $components['month_padded']];
			$separators = ['/', '-'];
			
			foreach ($day_formats as $day) {
				foreach ($month_formats as $month) {
					foreach ($separators as $sep) {
						
						$combinations[] = "{$day}{$sep}{$month}{$sep}{$components['year']}";
						$combinations[] = "{$month}{$sep}{$day}{$sep}{$components['year']}";
						$combinations[] = "{$components['year']}{$sep}{$month}{$sep}{$day}";
						$combinations[] = "{$month}{$sep}{$components['year']}{$sep}{$day}";

					}
				}
			}
			
			return $combinations;
		}

		public static function isValidTime($time){
			$patterns = [
				'/^(?:[01]?\d|2[0-3]):[0-5]\d:[0-5]\d$/',               // 24h H:MM:SS or HH:MM:SS
				'/^(?:[01]?\d|2[0-3]):[0-5]\d$/',                       // 24h H:MM or HH:MM
				'/^(0?[1-9]|1[0-2]):[0-5]\d:[0-5]\d\s*(AM|PM)$/i',     // 12h H:MM:SS AM/PM or HH:MM:SS AM/PM
				'/^(0?[1-9]|1[0-2]):[0-5]\d\s*(AM|PM)$/i'              // 12h H:MM AM/PM or HH:MM AM/PM
			];
			
			foreach($patterns as $pattern){
				if(preg_match($pattern, $time)){
					return true;
				}
			}
			return false;
		}

		public static function convertToStandardTime($time) {
			
			if(!self::isValidTime($time)){
				return '';
			}
			
			$time = trim($time);
			
			
			if(preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(AM|PM)$/i', $time, $matches)){
				$hours = (int)$matches[1];
				$minutes = (int)$matches[2];
				$seconds = isset($matches[3]) ? (int)$matches[3] : 0;
				$ampm = strtoupper($matches[4]);
				
				
				if($ampm === 'AM'){
					if($hours === 12){
						$hours = 0; // 12:xx AM becomes 00:xx
					}
				}else{
					if($hours !== 12){
						$hours += 12; // 1-11 PM becomes 13-23
					}
					// 12:xx PM stays as 12:xx
				}
				
				return sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);

			}
			
			// It's 24-hour format
			if(preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $time, $matches)){
				$hours = (int)$matches[1];
				$minutes = (int)$matches[2];
				$seconds = isset($matches[3]) ? (int)$matches[3] : 0;
				
				return sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
			}
			
			return ''; // Should not reach here if isValidTime worked correctly
		}

		public static function isValidPhoneNumber($phone){
			// Check if string contains only digits and optional + at the beginning
			if(!preg_match('/^\+?\d+$/', $phone)){
				return false;
			}
			
			// If it starts with +, ensure there's at least one digit after it
			if(str_starts_with($phone, '+')){
				return strlen($phone) > 1;
			}
			
			// If no +, just ensure it's not empty (already checked it's all digits)
			return strlen($phone) > 0;
		}

		public static function onlyLettersAndNumbers(string $input) : string{
			return strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $input));
		}

		public static function jsonTimeToAmPm($json){
			
			if(!is_string($json)){
				return null;
			}
			
			$time_data = json_decode($json, true);
			
			if(json_last_error() !== JSON_ERROR_NONE || !is_array($time_data)){
				return null;
			}
			
			$hours = isset($time_data['hours']) ? (int)$time_data['hours'] : 0;
			$minutes = isset($time_data['minutes']) ? (int)$time_data['minutes'] : 0;
			$seconds = isset($time_data['seconds']) ? (int)$time_data['seconds'] : 0;
			
			if($hours < 0 || $hours > 23 || $minutes < 0 || $minutes > 59 || $seconds < 0 || $seconds > 59){
				return null;
			}

			$ampm = $hours >= 12 ? 'PM' : 'AM';
			$display_hours = $hours % 12;
			$display_hours = $display_hours === 0 ? 12 : $display_hours;
			
			return sprintf('%02d:%02d %s', $display_hours, $minutes, $ampm);

		}

		public static function replaceWithUnderscores(string $input): string{
			// return strtolower(preg_replace('/[^a-zA-Z0-9]/', '_', $input));
			// lowercase
			$str = strtolower($input);

			// replace non-alphanumerics with _
			$str = preg_replace('/[^a-z0-9]/', '_', $str);

			// trim leading/trailing _
			$str = preg_replace('/^_+|_+$/', '', $str);

			// if starts with a digit, prefix with 'c'
			$str = preg_replace('/^(\d)/', 'c$1', $str);

			return $str;
		}

		public static function isValidISODateTime($datetime){

			// JavaScript's toISOString() produces a format like YYYY-MM-DDTHH:mm:ss.sssZ
			// The 'T' separates date and time, 'Z' indicates UTC.
			// The milliseconds part ('.sss') is optional in ISO 8601, but common in JS.
			// We'll try to parse with and without milliseconds for robustness.

			// Format with milliseconds
			$format_with_ms = 'Y-m-d\TH:i:s.v\Z'; 
			// Format without milliseconds (or with only seconds)
			$format_without_ms = 'Y-m-d\TH:i:s\Z';

			// Attempt to create a DateTime object from the string using the format with milliseconds
			$datetime_with_ms = DateTime::createFromFormat($format_with_ms, $datetime);
			$errors_with_ms = DateTime::getLastErrors();

			// If parsing with milliseconds failed or resulted in warnings, try without milliseconds
			if($datetime_with_ms === false || !empty($errors_with_ms['warnings']) || !empty($errors_with_ms['errors'])){
				$datetime_without_ms = DateTime::createFromFormat($format_without_ms, $datetime);
				$errors_without_ms = DateTime::getLastErrors();
				
				// Check if parsing without milliseconds was successful and without errors
				return $datetime_without_ms !== false && empty($errors_without_ms['warnings']) && empty($errors_without_ms['errors']);
			}

			// If parsing with milliseconds was successful and without errors
			return true;
		}

		public static function NormalizeColumnName(string $column):string{
			$column = str_ireplace('_id', '', $column);
			return ucfirst(strtolower(str_ireplace('_', ' ', $column)));
		}

		public static function isMySQLDateTime($date){
			$format = 'Y-m-d H:i:s';
			$d = \DateTime::createFromFormat($format, $date);
			return $d && $d->format($format) === $date;
		}

		public static function fixMonthNames(string $date_string):string{
			$months = ['jan' => 'Jan', 'feb' => 'Feb', 'mar' => 'Mar', 'apr' => 'Apr',
               'may' => 'May', 'jun' => 'Jun', 'jul' => 'Jul', 'aug' => 'Aug',
               'sep' => 'Sep', 'oct' => 'Oct', 'nov' => 'Nov', 'dec' => 'Dec'];
    
    		return str_ireplace(array_keys($months), array_values($months), $date_string);
		}

		public static function fetchCoutries() : SupportCollection{

			$countries = Country::orderBy('country_name', 'asc')->get()->map(function($country){
				return [
					'value'	=>	$country->id,
					'text'	=>	$country->country_name,
				];
			});
			
			return $countries;

		}

		public static function fetchDefaultCompanyById(int $company_id) : ?Company {
			$company = Company::where([['id', '=', $company_id], ['default', '=', 1]])->first();
			return $company;
		}

		/**
		 * convertTimezone function
		 *
		 * @param integer $timezone_offset_minutes
		 * @param string $date
		 * @param boolean $dateonly
		 * @return string
		 */
		public static function convertTimezone(int $timezone_offset_minutes, string $date, bool $dateonly = false) : string {
			
			$carbon = Carbon::create($date);

			if($timezone_offset_minutes < 0){
				$carbon = $carbon->subMinutes(abs($timezone_offset_minutes));
			}else{
				$carbon = $carbon->addMinutes(abs($timezone_offset_minutes));
			}

			return ($dateonly) ? $carbon->format('Y-m-d') : $carbon->format('Y-m-d H:i:s');

		}

		/**
		 * formatTimezoneDatetime function
		 *
		 * @param string $date
		 * @param string $timezone
		 * @param boolean $show_time
		 * @param boolean $sql_format
		 * @return string
		 */
		public static function formatTimezoneDatetime(string $date, string $timezone = 'Etc/UTC', bool $show_time = false, bool $sql_format = false) : string {

			$date_obj = Carbon::parse($date)->clone()->setTimezone($timezone);

			if(!$sql_format){
				return $show_time ? $date_obj->format('d-M-Y H:i:s') : $date_obj->format('d-M-Y');
			}

			return $show_time ? $date_obj->format('Y-m-d H:i:s') : $date_obj->format('Y-m-d');
		}

		/**
		 * isCustomColumn function
		 *
		 * @param array $column
		 * @return boolean
		 */
		public static function isCustomColumn(array $column): bool {
			return ($column['mapped'] === null || $column['mapped'] === '') && $column['type'] === 'custom';
		}

		/**
		 * generateFieldName function
		 *
		 * @param array $column
		 * @param array $custom_tax_ids
		 * @return string
		 */
		public static function generateFieldName(array $column, array $custom_tax_ids): string {

			$underscored = self::replaceWithUnderscores($column['text']);
			return in_array($column['id_column'], $custom_tax_ids) ? 'custom_tax_' . $underscored : 'normal_' . $underscored;

		}

		/**
		 * removeBetween function
		 *
		 * @param string $start
		 * @param string $end
		 * @param string $content
		 * @return string
		 */
		public static function removeBetween(string $start, string $end, string $content) : string {

			$start_pos = strpos($content, $start);
			$end_pos = strpos($content, $end);

			if($start_pos === false || $end_pos === false){
				return $content;
    		}

			$text_start = $start_pos + strlen($start);
			
			return substr($content, 0, $text_start).substr($content, $end_pos);

		}

		/**
		 * generateDropdownData function
		 *
		 * @param array $data
		 * @param string $text_key
		 * @param string $value_key
		 * @return array
		 */
		public static function generateDropdownData(array $data, string $text_key, string $value_key) : array {

			$dropdown = [];

			foreach($data as $entry){
				$dropdown[] = [
					'text'	=>	$entry[$text_key],
					'value'	=>	$entry[$value_key]
				];
			}

			return $dropdown;

		}

		/**
		 * toCents function
		 *
		 * @param string $amount
		 * @return integer
		 */
		public static function toCents(string $amount) : int {
			return BigDecimal::of($amount)->multipliedBy(100)->toScale(2, RoundingMode::HalfUp)->toInt();
		}

		/**
		 * getRefundStatusForInvoice function
		 *
		 * @param BigDecimal $total
		 * @param BigDecimal $balance_due
		 * @param BigDecimal $refunded_amount
		 * @return integer
		 */
		public static function getRefundStatusForInvoice(BigDecimal $total, BigDecimal $balance_due, BigDecimal $refunded_amount) : int {

			$paid_amount = $total->minus($balance_due);

			$zero = BigDecimal::of(0);

			$refund_status = RefundStatus::NONE->value;

			if($refunded_amount->isLessThan($paid_amount) && $refunded_amount->isGreaterThan($zero)){
				$refund_status = RefundStatus::PARTIALLY_REFUNDED->value;
			}else if($refunded_amount->isEqualTo($paid_amount) && $refunded_amount->isGreaterThan($zero)){
				$refund_status = RefundStatus::REFUNDED->value;
			}

			return $refund_status;

		}

		/**
		 * getRefundStatusForPayment function
		 *
		 * @param BigDecimal $amount
		 * @param BigDecimal $refunded_amount
		 * @return integer
		 */
		public static function getRefundStatusForPayment(BigDecimal $amount, BigDecimal $refunded_amount) : int {

			$zero = BigDecimal::of(0);

			$refund_status = RefundStatus::NONE->value;

			if($refunded_amount->isGreaterThan($zero)){
				if($refunded_amount->isLessThan($amount)){
					$refund_status = RefundStatus::PARTIALLY_REFUNDED->value;
				}else if($refunded_amount->isEqualTo($amount)){
					$refund_status = RefundStatus::REFUNDED->value;
				}
			}

			return $refund_status;

		}

	}