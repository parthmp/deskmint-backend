<?php

namespace App\Services\Invoice;

use App\Enums\Invoices\ArchivedStatus;
use App\Enums\Refunds\RefundStatus;
use App\Helpers\General;
use App\Helpers\Sanitize;
use App\Models\Invoice;
use App\Models\InvoiceCustomFieldValue;
use App\Models\InvoicesCustomField;
use App\Modules\CustomFields\CustomFields;
use App\Modules\DataTable\Requests\DataTableRequest;
use App\Modules\EasyIndex\EasyIndex;
use App\Modules\InvoiceGeneration\InvoiceDBOperations;
use App\Modules\InvoiceGeneration\InvoiceSettingsResolver;
use App\Modules\Payment\Enums\InvoiceStatus;
use App\Modules\Payment\Enums\PaymentGateway;
use App\Repositories\Invoice\InvoiceRepository;
use App\Repositories\SettingsSection\SettingsSectionRepository;
use App\Services\HandleInvoiceNumbers;
use App\Services\Invoice\Exceptions\InvoiceException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;


class InvoiceFetchService{

	public function __construct(
		private InvoiceValidationService $invoice_validation_service,
		private InvoiceSettingsService $invoice_settings_service,
		private CustomFields $custom_fields,
		private SettingsSectionRepository $settings_section_repository,
		private EasyIndex $easy_index,
		private InvoiceRepository $invoice_repository,
		private InvoiceSettingsResolver $invoice_settings_resolver,
		private InvoiceDBOperations $invoice_db_operations
	){}

	/**
	 * fetchInitialData function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @return array
	 */
	public function fetchInitialData(Request $request, int $company_id) : array {
		
		if(!$this->invoice_validation_service->validateTimezoneOffeset($request)){
			throw new InvoiceException("Invalid request", "invalid_timezone", config('global.error_code'));
		}

		$timezone = (string) Sanitize::input($request->input('timezone'));

		$invoice_settings = $this->invoice_settings_service->setCompany($company_id);

		$fields = $this->custom_fields->fetchCustomFields(InvoicesCustomField::class, $company_id);

		// /* get payment integration data */
		//$gateways = $this->settings_section_repository->getGateWayNames((int) $company_id);
		$gateways = PaymentGateway::configuredOptions((int) $company_id);
		
		return [
			'invoice_number'	=>	(new HandleInvoiceNumbers((int) $company_id, $invoice_settings->getInvoiceNumbers(), (string) $timezone))->getNextInvoiceNumber(),
			'product_columns' 	=> 	$invoice_settings->getProductColumns(),
			'total_fields' 		=> 	$invoice_settings->getTotalFields(),
			'custom_fields'		=>	$this->custom_fields->printCustomFields($fields),
			'gateways'			=>	$gateways
		];
		
	}

	/**
	 * fetchIndex function
	 *
	 * @param Request $request
	 * @param string $segment
	 * @return array
	 */
	public function fetchIndex(DataTableRequest $request, string $segment) : array {
		
		$joins = [
					[
						'table' => 'invoices_flat',
						'first' => 'invoices.id',
						'operator' => '=',
						'second' => 'invoices_flat.invoice_id',
						'columns' => '' //this will be replaced by EasyIndex class.
					],
					// [
					// 	'table' => 'clients',
					// 	'first' => 'clients.id',
					// 	'operator' => '=',
					// 	'second' => 'invoices.client_id',
					// 	'columns' => ['clients.first_name as first_name', 'clients.last_name as last_name', 'clients.client_company_name as client_company']
					// ],
					[
						'table' => 'currencies',
						'first' => 'currencies.id',
						'operator' => '=',
						'second' => 'invoices.currency_id',
						'columns' => ['currencies.code as c_code']
					],
					// [
					// 	'table' => 'countries as b_countries',
					// 	'first' => 'clients.billing_country_id',
					// 	'operator' => '=',
					// 	'second' => 'b_countries.id',
					// 	'columns' => ['b_countries.country_name as b_country_name']
					// ],
					// [
					// 	'table' => 'countries as s_countries',
					// 	'first' => 'clients.shipping_country_id',
					// 	'operator' => '=',
					// 	'second' => 's_countries.id',
					// 	'columns' => ['s_countries.country_name as s_country_name']
					// ],
					// [
					// 	'table' => 'industries',
					// 	'first' => 'clients.industry_id',
					// 	'operator' => '=',
					// 	'second' => 'industries.id',
					// 	'columns' => ['industries.industry_name as industry_name']
					// ]
				];

			$default_columns = [
				'searchable_columns'	=>	['invoices.invoice_number', 'invoices.total', 'currencies.code', 'invoices.status', 'invoices.first_name', 'invoices.last_name', 'invoices.full_name'],
				'searchable_dates'		=>	['invoices.created_at', 'invoices.due_date', 'invoices.invoice_date', 'invoices.last_reminder_sent_at'],
				'show_columns'			=>	[
					[
						'label'	=>	'invoice_number',
						'text'	=>	'Invoice#',
					],
					[
						'label'	=>	'invoice_date',
						'text'	=>	'Invoice date',
					],
					[
						'label'	=>	'due_date',
						'text'	=>	'Due date',
					],
					[
						'label'	=>	'total',
						'text'	=>	'Total',
					],
					[
						'label'	=>	'c_code',
						'text'	=>	'Currency',
					],
					[
						'label'	=>	'status',
	 					'text'	=>	'Status',
					],
					[
						'label'	=>	'full_name',
	 					'text'	=>	'Full name',
					],
					[
						'label'	=>	'created_at',
	 					'text'	=>	'Added on',
					]
				],
			];

			$company_id = (int) Sanitize::input($request->input('company_id'));

			$gateways = PaymentGateway::configuredOptions($company_id, false);

			$rewrites = [
				'data' => [
					'invoices.discount_type' => [
						1	=>	'Percentage',
						2	=>	"Amount"
					],
					'invoices.status' => [
						InvoiceStatus::DRAFT->value					=>	InvoiceStatus::DRAFT->label(),
						InvoiceStatus::SENT->value					=>	InvoiceStatus::SENT->label(),
						InvoiceStatus::CANCELLED->value				=>	InvoiceStatus::CANCELLED->label(),
						InvoiceStatus::PARTIALLY_PAID->value		=>	InvoiceStatus::PARTIALLY_PAID->label(),
						InvoiceStatus::PAID->value					=>	InvoiceStatus::PAID->label()
					],
					'invoices.refund_status' => [
						RefundStatus::NONE->value					=>	RefundStatus::NONE->label(),
						RefundStatus::PARTIALLY_REFUNDED->value		=>	RefundStatus::PARTIALLY_REFUNDED->label(),
						RefundStatus::REFUNDED->value				=>	RefundStatus::REFUNDED->label(),
					],
					'invoices.smart_credit_notes' => [
						0	=>	'Disabled',
						1	=>	'Enabled'
					],
					'invoices.payment_gateway' => $gateways
				],
				'ui'	=>	[
					'smart_credit_notes'	=>	[
						[
							'type'			=>	'label',
							'highlight'		=>	'error',
							'text'			=>	'Disabled',
							'value'			=>	0,
						],
						[
							'type'			=>	'label',
							'highlight'		=>	'success',
							'text'			=>	'Enabled',
							'value'			=>	1,
						]
					],
					'discount_type'	=>	[
						[
							'type'			=>	'label',
							'highlight'		=>	'success',
							'text'			=>	'Percentage',
							'value'			=>	1,
						],
						[
							'type'			=>	'label',
							'highlight'		=>	'success',
							'text'			=>	'Amount',
							'value'			=>	2,
						]
					],
					'refund_status'	=>	[
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	RefundStatus::NONE->label(),
							'value'		=>	RefundStatus::NONE->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'error',
							'text'		=>	RefundStatus::PARTIALLY_REFUNDED->label(),
							'value'		=>	RefundStatus::PARTIALLY_REFUNDED->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'error',
							'text'		=>	RefundStatus::REFUNDED->label(),
							'value'		=>	RefundStatus::REFUNDED->value
						]
					],
					'status'	=>	[
						[
							'type'		=>	'label',
							'highlight'	=>	'error',
							'text'		=>	InvoiceStatus::CANCELLED->label(),
							'value'		=>	InvoiceStatus::CANCELLED->value,
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	InvoiceStatus::DRAFT->label(),
							'value'		=>	InvoiceStatus::DRAFT->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'success',
							'text'		=>	InvoiceStatus::SENT->label(),
							'value'		=>	InvoiceStatus::SENT->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'success',
							'text'		=>	InvoiceStatus::PARTIALLY_PAID->label(),
							'value'		=>	InvoiceStatus::PARTIALLY_PAID->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'success',
							'text'		=>	InvoiceStatus::PAID->label(),
							'value'		=>	InvoiceStatus::PAID->value
						]
					],
					'payment_gateway'	=>	[
						
					]
				]

			];

		foreach($gateways as $gateway_key => $gateway){
			$rewrites['ui']['payment_gateway'][] = [
				'type'		=>	'label',
				'highlight'	=>	'info',
				'text'		=>	$gateway,
				'value'		=>	$gateway_key
			];
		}

		$archived_status = ArchivedStatus::NO->value;

		if($segment === 'archived'){
			$archived_status = ArchivedStatus::YES->value;
		}

		$archived_filter = [['is_archived', '=', $archived_status]];


		$filter_data = $this->getFilterData($request, 'invoices');

		$merged_filter = array_merge($archived_filter, $filter_data);

		return $this->easy_index->setType('invoice')->setAndWhere($merged_filter)->setCustomFieldClass(InvoicesCustomField::class)->setJoins($joins)->setExceptionClass(InvoiceException::class)->setRequest($request)->setDefaultColumns($default_columns)->setAdditionalSearchables([ /* map additional searchables here for deep joins */
			'c_code'				=>		'currencies.code'
		 ])->setRewrites($rewrites)->setModel(Invoice::class)->fetchIndex();
	}

	/**
	 * getFilterData function
	 *
	 * @param Request $request
	 * @param string $table
	 * @return array
	 */
	private function getFilterData(Request $request, string $table) : array {

		$columns = Schema::getColumnListing($table);

		$fields = [];

		$filter_data = (string) Sanitize::input($request->input('filter_data'));
		if($filter_data){
			
			$filter_data_array = json_decode(base64_decode($filter_data), true);

			if(!empty($filter_data_array)){
				foreach($filter_data_array as $filter){

					if(in_array($filter['filter_key'], $columns)){
						$fields[] = [
							$filter['filter_key'], '=', $filter['filter_value']
						];
					}
					
				}
			}
		}

		return $fields;

	}
	
	
	/**
	 * assembleProductRowsForEdit function
	 *
	 * @param integer $company_id
	 * @param integer|null $invoice_id
	 * @param Collection|null $items_passed
	 * @param array|null $rows_settings_passed
	 * @return array
	 */
	public function assembleProductRowsForEdit(int $company_id, ?int $invoice_id, ?Collection $items_passed = null, ?array $rows_settings_passed = null) : array {

		$rows_settings = $rows_settings_passed;

		if(!$rows_settings_passed){
			$this->invoice_settings_resolver = $this->invoice_settings_resolver->setCompanyId($company_id)->setInvoiceId($invoice_id);
			$rows_settings = $this->invoice_settings_resolver->fetchCurrentRowsSettings();
		}
		
		$items = $items_passed;

		if(!$items_passed){
			$items = $this->invoice_db_operations->setCompanyId($company_id)->setInvoiceId($invoice_id)->execRequiredSettings()->fetchInvoiceItemsWithCustomCols();
		}
		
		
		
		$rows = [];
		$row_index = 0;

		foreach($items as $item){

			$temp = [];

			$temp['id'] = Str::uuid();
			$temp['row_index'] = $row_index;
			$temp['row_uuid'] = $item->row_uuid;
			$temp['line_subtotal'] = $item->line_subtotal;
			$temp['tax_amount'] = $item->tax_amount;
			$temp['line_total'] = $item->line_total;

			foreach($rows_settings as $rows_setting){

				if($rows_setting['type'] === 'normal'){
					if($rows_setting['value'] === 'unit_cost'){
						$rows_setting['value'] = 'unit_price';
					}

					$mapped = $rows_setting['mapped'];

					if($mapped[0] === 'tax'){
						$temp['tax'] = (float) $item->tax;
					}else{
						if($mapped[0] === 'product_id'){
							$temp['product_id'] = $item->product->id;
							$temp['item'] = $item->product->product_name;
						}else{
							$temp[$rows_setting['value']] = $item->{$mapped[0]};
						}
						
					}

				}else{
					//for custom product row fields.
					if((int) $rows_setting['tax'] === 1){

						//for tax fields
						$key = 'custom_tax_'.General::replaceWithUnderscores($rows_setting['text']);

					}else{
						$key = 'normal_'.General::replaceWithUnderscores($rows_setting['value']);
					}

					$temp[$key] = '';
					foreach($item->custom_field_values as $custom_field){
						if((string) $custom_field->row_uuid === (string) $item->row_uuid && (int) $custom_field->apc_field_id === (int) $rows_setting['id_column']){
							$temp[$key] = $custom_field->value;
						}
					}
				}	

				
			}

			$rows[] = $temp;

			$row_index++;

		}
		
		return $rows;

	}	

	/**
	 * fetchInvoice function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchInvoice(int $company_id, int $invoice_id) : array {
		
		$invoice = $this->invoice_repository->fetchById($invoice_id);

		if(empty($invoice)){
			throw new InvoiceException('invalid invoice id', 'invalid_invoice_id', config('global.error_code'));
		}
		
		unset($invoice->pattern_matched);
		unset($invoice->scan_chars);
		unset($invoice->settings_snapshot);

		//$product_columns = $this->invoice_repository->fetchCustomProductColumnValues($invoice_id, $company_id);

		$custom_fields = $this->custom_fields->fetchCustomFieldValues($invoice_id, 'invoice', InvoiceCustomFieldValue::class);
		
		$product_rows = $this->assembleProductRowsForEdit($company_id, $invoice_id);

		return [
			'invoice'			=>	$invoice,
			'custom_fields' 	=> 	$custom_fields,
			'product_rows'		=>	$product_rows,
			'locked'			=>	((int) $invoice->status !== (int) InvoiceStatus::DRAFT->value && (int) $invoice->status !== (int) InvoiceStatus::SENT->value),
			'cancelled'			=>	((int) $invoice->status === (int) InvoiceStatus::CANCELLED->value)
		];

	}

	/**
	 * fetchSnapshot function
	 *
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchSnapshot(int $invoice_id) : array {
		return $this->invoice_repository->fetchInvoiceSnapshot($invoice_id);
	}

	/**
	 * fetchInvoiceLedger function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchInvoiceLedger(int $company_id, int $invoice_id) : array {
		
		$ledger_rows = $this->invoice_repository->fetchInvoiceLedger($company_id, $invoice_id);

		$entries['rows'] = [];
		$entries['meta'] = [];
		
		$applied_sum = BigDecimal::of(0);
		
		foreach($ledger_rows as $row){

			$applied_sum = $applied_sum->plus(BigDecimal::of($row['applied']));

			$temp = [];

			$temp['applied'] = $row['applied'];
			$temp['applied_at'] = Carbon::parse($row['applied_at'])->toISOString();
			$temp['currency'] = $row['credit_currency'];

			$temp['type'] = 'Credit';
			$temp['id_number'] = $row['credit_number'];

			if($row['payment_number']){
				$temp['type'] = 'Payment';
				$temp['id_number'] = $row['payment_number'];
				$temp['currency'] = $row['payment_currency'];
			}
			

			$entries['rows'][] = $temp;

		}

		$entries['meta']['total_applied'] = $applied_sum->toScale(2, RoundingMode::HalfUp)->__toString();
		
		return $entries;

	}

}