<?php

namespace App\Services\RecurringInvoice;

use App\Enums\RecurringInvoices\Frequencies;
use App\Enums\RecurringInvoices\RecurringInvoiceStatus;
use App\Exceptions\RecurringInvoiceException;
use App\Helpers\General;
use App\Helpers\Sanitize;
use App\Models\InvoiceCustomFieldValue;
use App\Models\Payment;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceCustomFieldValue;
use App\Models\RecurringInvoicesCustomField;
use App\Models\SubscriptionPlan;
use App\Modules\CustomFields\CustomFields;
use App\Modules\DataTable\Requests\DataTableRequest;
use App\Modules\EasyIndex\EasyIndex;
use App\Modules\InvoiceGeneration\InvoiceSnapshot;
use App\Modules\Payment\Enums\PaymentGateway;
use App\Modules\Payment\Gateways\Payment as GatewaysPayment;
use App\Modules\Payment\Gateways\Stripe\DTO\UpdateSubscription;
use App\Modules\RecurringInvoice\Actions\UpdateNextInvoiceOn;
use App\Modules\RecurringInvoice\DB\DB;
use App\Modules\RecurringInvoice\RecurringInvoice as RecurringInvoiceModule;
use App\Modules\Settings\Settings;
use App\Repositories\Client\ClientRepository;
use App\Repositories\Invoice\InvoiceRepository;
use App\Repositories\PaymentType\PaymentTypeRepository;
use App\Repositories\RecurringInvoice\RecurringInvoiceRepository;
use App\Services\Invoice\InvoiceBaseService;
use App\Services\Invoice\InvoiceCalculationService;
use App\Services\Invoice\InvoiceFetchService;
use App\Services\Invoice\InvoiceValidationService;
use App\Traits\InvoiceBase;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use \Illuminate\Support\Str;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\RateLimitException;

class RecurringInvoiceService {

	use InvoiceBase;

	public function __construct(
		private InvoiceValidationService $invoice_validation_service,
		private CustomFields $custom_fields,
		private RecurringInvoiceValidationService $recurring_invoice_validation_service,
		private RecurringInvoiceRepository $recurring_invoice_repository,
		private ClientRepository $client_repository,
		private InvoiceBaseService $invoice_base_service,
		private InvoiceCalculationService $invoice_calculation_service,
		private RecurringInvoiceModule $recurring_invoice_module,
		private PaymentTypeRepository $payment_type_repository,
		private InvoiceFetchService $invoice_fetch_service,
		private DB $db,
		private EasyIndex $easy_index,
		private Settings $settings,
		private UpdateNextInvoiceOn $update_next_invoice_on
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
			throw new RecurringInvoiceException("Invalid request", "invalid_timezone", config('global.error_code'));
		}

		$timezone = (string) Sanitize::input($request->input('timezone'));

		
		$all_settings = $this->db->fetchSettings((int) $company_id);
		$product_column_settings = $this->db->fetchProductRowsSettings(null, $all_settings, (int) $company_id);
		
		$fields = $this->custom_fields->fetchCustomFields(RecurringInvoicesCustomField::class, $company_id);

		$gateways = PaymentGateway::configuredOptions((int) $company_id);

		$freqs = Frequencies::dropdownData();

		$payment_types = General::generateDropdownData($this->payment_type_repository->fetchAllPaymentTypes()->toArray(), 'payment_type', 'id');
		
		return [
			'product_columns' 			=> 	$product_column_settings,
			'custom_fields'				=>	$this->custom_fields->printCustomFields($fields),
			'gateways'					=>	$gateways,
			'frequencies'				=>	$freqs,
			'payment_types'				=>	$payment_types,
			'custom_frequency_value'	=> 	Frequencies::CUSTOM->value,
			'none_gateway_value'		=> 	PaymentGateway::NONE->value
		];

	}

	/**
	 * validate function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @return boolean
	 */
	public function validate(Request $request, int $company_id) : bool {
		return $this->recurring_invoice_validation_service->validate($request, $company_id);
	}

	/**
	 * validateForEdit function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @return boolean
	 */
	public function validateForEdit(Request $request, int $company_id, int $recurring_invoice_id) : bool {
		return $this->recurring_invoice_validation_service->validateForEdit($request, $company_id, $recurring_invoice_id);
	}

	/**
	 * assembleData function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @param integer|null $recurring_invoice_id
	 * @return array
	 */
	private function assembleData(Request $request, int $company_id, ?int $recurring_invoice_id = null) : array {

		$update = $recurring_invoice_id !== null;

		$client_id = (int) Sanitize::input($request->input('data.invoice_details.client.client_id'));
		$client = $this->client_repository->fetchById($client_id, ['currency_id']);

		$po_number = '';
		if($request->has('data.invoice_details.po_number')){
			$po_number = (string) Sanitize::input($request->input('data.invoice_details.po_number'));
		}
		
		$discount_array = $this->invoice_base_service->getDiscountNumberAndType($request);
		$discount_type = 'amount';
		if($discount_array['discount_type'] === 'percentage'){
			$discount_type = 'percentage';
		}

		$product_rows = $this->filterValidProductRows($request->input('data.product_rows'), $company_id);

		$totals = $this->invoice_calculation_service->calculateInvoice($product_rows, $discount_type, $discount_array['discount_number']);
		$global_total = $totals['global_total'];
		$global_subtotal = $totals['global_subtotal'];
		$global_tax_amount = $totals['global_tax_amount'];
		$global_discount_amount_post_tax = $totals['global_discount_amount_post_tax'];
		$global_discount_amount_pre_tax = $totals['global_discount_amount_pre_tax'];

		$invoice_terms = '';
		if($request->filled('data.invoice_terms')){
			$invoice_terms = Sanitize::input($request->input('data.invoice_terms') ?? '');
		}

		$payment_gateway = (int) Sanitize::input($request->input('settings.payment_gateway'));

		$subscription_start_datetime = (string) Sanitize::input($request->input('settings.subscription_start_datetime'));

		$payment_type = null;
		$next_invoice_on = null;
		if($payment_gateway === PaymentGateway::NONE->value){
			$payment_type = (int) Sanitize::input($request->input('settings.payment_type'));
			$next_invoice_on = General::formatTimezoneDatetime($subscription_start_datetime, 'UTC', true, true);
		}

		if($update){
			$next_invoice_on = (string) Sanitize::input($request->input('settings.subscription_start_datetime'));
			$next_invoice_on = Carbon::parse($next_invoice_on, 'UTC')->format('Y-m-d H:i:s');
		}

		
		$frequency = (int) Sanitize::input($request->input('settings.frequency'));
		$custom_frequency_days = (int) Sanitize::input($request->input('settings.custom_frequency_days'));
		
		$mark_invoices_paid = (bool) Sanitize::input($request->input('settings.mark_invoices_paid'));
		$send_email = (bool) Sanitize::input($request->input('settings.send_email'));
		$timezone = (string) Sanitize::input($request->input('timezone'));

		$send_email_for_invoice = (bool) $request->input('settings.send_email_for_invoice');
		$smart_credit_notes = ((bool) $request->input('settings.smart_credit_notes')) ? 1 : 0;
		
		
		if($send_email_for_invoice){
			$send_email_for_invoice = 1;
		}else{
			$send_email_for_invoice = 0;
		}

		
		$status = RecurringInvoiceStatus::DRAFT->value;
		
		if($send_email){
			$status = RecurringInvoiceStatus::SENT->value;
			if((int) $payment_gateway !== PaymentGateway::NONE->value){
				$status = RecurringInvoiceStatus::PENDING_APPROVAL->value;
			}
		}

		if($frequency !== Frequencies::CUSTOM->value){
			$custom_frequency_days = 0;
		}

		if((int) $payment_gateway !== PaymentGateway::NONE->value){
			$mark_invoices_paid = 1;
		}

		
		

		$all_settings = $this->db->fetchSettings($company_id);

		$snapshot_data['general_settings'] = $this->db->fetchGeneralSettings($all_settings);
		$snapshot_data['client_settings'] = $this->db->fetchClientDetails($all_settings);
		$snapshot_data['company_settings'] = $this->db->fetchCompanyDetails($company_id, $all_settings);
		$snapshot_data['invoice_settings'] = $this->db->fetchInvoiceDetails($company_id, $all_settings);
		$snapshot_data['product_column_settings'] = $this->db->fetchProductRowsSettings(null, $all_settings, (int) $company_id);
		$snapshot_data['total_field_settings'] = $this->db->fetchTotalFieldsDetails($all_settings);
		$company = $this->db->fetchCompany((int) $company_id, ['logo', 'invoice_terms', 'invoice_footer'])->toArray();
		$snapshot_data['company_logo'] = $company['logo'] ?? '';
		$snapshot_data['terms'] = $company['invoice_terms'] ?? '';
		$snapshot_data['footer'] = $company['invoice_footer'] ?? '';
		
		return [
			'uuid'						=>	Str::uuid(),
			'company_id'				=>	$company_id,
			'client_id'					=>	$client_id,
			'currency_id'				=>	$client->currency_id,
			'po_number'					=>	$po_number,
			'discount'					=>	$discount_array['discount_number'],
			'discount_type'				=>	($discount_type === 'amount') ? DISCOUNT_TYPE_AMOUNT : DISCOUNT_TYPE_PERCENTAGE,
			'discount_amount_post_tax'	=>	$global_discount_amount_post_tax,
			'discount_amount_pre_tax'	=>	$global_discount_amount_pre_tax,
			'subtotal'					=>	$global_subtotal,
			'tax_amount'				=>	$global_tax_amount,
			'total'						=>	$global_total,
			'status'					=>	$status,
			'invoice_terms'				=>	$invoice_terms,
			'payment_gateway'			=>	$payment_gateway,
			'payment_type_id'			=>	$payment_type,
			'frequency'					=>	$frequency,
			'custom_frequency_days'		=>	$custom_frequency_days,
			'mark_paid_automatically'	=>	$mark_invoices_paid,
			'smart_credit_notes'		=>	$smart_credit_notes,
			'timezone'					=>	$timezone,
			'send_invoice_email'		=>	$send_email_for_invoice,
			'next_invoice_on'			=>	$next_invoice_on,
			'hidden_sent_at'			=>	now(),
			'rows'						=>	$totals['rows'],
			'settings_snapshot'			=>	json_encode($snapshot_data)
		];
	}

	private function upsertItems(int $recurring_invoice_id, array $rows) : void {

		$items = [];
		foreach($rows as $row){

			$temp = [];

			$temp['row_uuid'] = (string) Sanitize::input($row['row_uuid']);
			$temp['recurring_invoice_id'] = (int) $recurring_invoice_id;
			$temp['product_id'] = (int) Sanitize::input($row['product_id']);
			$temp['description'] = (string) Sanitize::input($row['description'] ?? '');
			$temp['unit_price'] = Sanitize::input($row['unit_price'] ?? 0);

			$temp['discount'] = Sanitize::input($row['discount'] ?? 0);
			$temp['discount_amount'] = Sanitize::input($row['discount_amount'] ?? 0);

			$temp['quantity'] = (int) Sanitize::input($row['quantity'] ?? 1);
			$temp['tax'] = Sanitize::input($row['tax'] ?? 0);
			$temp['tax_amount'] = Sanitize::input($row['tax_amount'] ?? 0);
			$temp['line_subtotal'] = Sanitize::input($row['line_subtotal'] ?? 0);
			$temp['line_total'] = Sanitize::input($row['line_total'] ?? 0);

			$items[] = $temp;
			
		}

		$this->recurring_invoice_repository->upsertRecurringInvoiceItems($items, $recurring_invoice_id);

	}

	/**
	 * prepareInsertData function
	 *
	 * @param array $product_rows
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @return array
	 */
	protected function prepareInsertData(array $product_rows, int $company_id, int $recurring_invoice_id): array {

		$recurring_invoice = $this->recurring_invoice_repository->fetchById($company_id, $recurring_invoice_id, ['settings_snapshot']);
		$snapshot = json_decode($recurring_invoice->settings_snapshot, true);
		$snapshot = $snapshot['product_column_settings'];

		$insert = [];

		$custom_tax_ids = $this->recurring_invoice_repository->getCustomTaxIds($company_id);

		foreach($snapshot as $user_defined_column){
			
			if(General::isCustomColumn($user_defined_column)){
				
				$custom_field_name = General::generateFieldName($user_defined_column, $custom_tax_ids);

				foreach($product_rows as $row){
					$temp = [];
					$temp['row_uuid'] = Sanitize::input($row['row_uuid']);
					$temp['recurring_invoice_id'] = (int) $recurring_invoice_id;
					$temp['apc_field_id'] = $user_defined_column['id_column'];
					$value = $row[$custom_field_name] ?? '';
					$temp['value'] = Sanitize::input($value);
					$insert[] = $temp;
				}

				

			}
			
			
		}

		return $insert;

	}

	/**
	 * upsertCustomProductRows function
	 *
	 * @param Request $request
	 * @param integer $recurring_invoice_id
	 * @param integer $company_id
	 * @return void
	 */
	public function upsertCustomProductRows(Request $request, int $recurring_invoice_id, int $company_id) : void {

		$product_rows_path = 'data.product_rows';
		$product_rows = $request->input($product_rows_path);
		$rows = $this->prepareInsertData($product_rows, $company_id, $recurring_invoice_id);
		$this->recurring_invoice_repository->upsertAdditionalColumnFieldValues($rows, ['row_uuid', 'recurring_invoice_id', 'apc_field_id'], ['value']);

	}

	/**
	 * save function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @param integer|null $recurring_invoice_id
	 * @return RecurringInvoice
	 */
	public function save(Request $request, int $company_id, ?int $recurring_invoice_id = null) : RecurringInvoice {
		
		$add = true;
		if($recurring_invoice_id){
			$add = false;
		}

		$data = $this->assembleData($request, $company_id, $recurring_invoice_id);
		$rows = $data['rows'];
		unset($data['rows']);

		$recurring_invoice = $this->recurring_invoice_repository->saveOrUpdate($data, $company_id, $recurring_invoice_id);
		$this->upsertItems($recurring_invoice->id, $rows);
		$this->custom_fields->upsertCustomFieldValues($request, $recurring_invoice->id, RecurringInvoicesCustomField::class, RecurringInvoiceCustomFieldValue::class, 'recurring_invoices_flat', 'recurring_invoice', $add);
		$this->upsertCustomProductRows($request, (int) $recurring_invoice->id, $company_id);

		return $recurring_invoice;

	}

	/**
	 * executeActions function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @param boolean $send_email
	 * @param boolean $start_subscription
	 * @return void
	 */
	public function executeActions(int $company_id, array $ids, bool $send_email, bool $start_subscription) : void {
		$this->recurring_invoice_module->setCompanyId($company_id)->setRecurringInvoiceIds($ids)->executeActions($send_email, $start_subscription);
		//$this->reccuring_invoice_module->setCompanyId($company_id)->setRecurringInvoiceIds($ids)->executeActions($send_email, false);
	}

	/**
	 * fetchIndex function
	 *
	 * @param DataTableRequest $request
	 * @return array
	 */
	public function fetchIndex(DataTableRequest $request) : array {

		$joins = [
					[
						'table' => 'recurring_invoices_flat',
						'first' => 'recurring_invoices.id',
						'operator' => '=',
						'second' => 'recurring_invoices_flat.recurring_invoice_id',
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
						'second' => 'recurring_invoices.currency_id',
						'columns' => ['currencies.code as c_code']
					],
					[
						'table' => 'clients',
						'first' => 'clients.id',
						'operator' => '=',
						'second' => 'recurring_invoices.client_id',
						'columns' => ['clients.full_name as full_name']
					],
					[
						'table' => 'payment_types',
						'first' => 'payment_types.id',
						'operator' => '=',
						'second' => 'recurring_invoices.payment_type_id',
						'columns' => ['payment_types.payment_type as payment_type']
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
				'searchable_columns'	=>	['recurring_invoices.id', 'recurring_invoices.uuid', 'recurring_invoices.total', 'currencies.code',  'recurring_invoices.payment_gateway','recurring_invoices.status', 'clients.full_name', 'recurring_invoices.frequency'],
				'searchable_dates'		=>	['recurring_invoices.created_at', 'recurring_invoices.sent_at', 'recurring_invoices.last_invoice_created_at', 'recurring_invoices.next_invoice_on'],
				'show_columns'			=>	[
					[
						'label'	=>	'id',
						'text'	=>	'ID',
					],
					[
						'label'	=>	'full_name',
						'text'	=>	'Name',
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
						'label'	=>	'payment_gateway',
						'text'	=>	'Gateway',
					],
					[
						'label'	=>	'status',
	 					'text'	=>	'Status',
					],
					[
						'label'	=>	'frequency',
	 					'text'	=>	'Frequency',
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
					
					'recurring_invoices.discount_type' => [
						1	=>	'Percentage',
						2	=>	"Amount"
					],
					'recurring_invoices.mark_paid_automatically' => [
						1	=>	'Yes',
						0	=>	"No"
					],
					'recurring_invoices.status' => [
						RecurringInvoiceStatus::DRAFT->value				=>	RecurringInvoiceStatus::DRAFT->label(),
						RecurringInvoiceStatus::SENT->value					=>	RecurringInvoiceStatus::SENT->label(),
						RecurringInvoiceStatus::ACTIVE->value				=>	RecurringInvoiceStatus::ACTIVE->label(),
						RecurringInvoiceStatus::PAUSED->value				=>	RecurringInvoiceStatus::PAUSED->label(),
						RecurringInvoiceStatus::PENDING_APPROVAL->value		=>	RecurringInvoiceStatus::PENDING_APPROVAL->label(),
						RecurringInvoiceStatus::PAYMENT_FAILED->value		=>	RecurringInvoiceStatus::PAYMENT_FAILED->label(),
						RecurringInvoiceStatus::EXPIRED->value				=>	RecurringInvoiceStatus::EXPIRED->label(),
						RecurringInvoiceStatus::CANCELLED->value			=>	RecurringInvoiceStatus::CANCELLED->label(),
					],
					'recurring_invoices.frequency' => [
						Frequencies::DAILY->value			=>	Frequencies::DAILY->label(),
						Frequencies::WEEKLY->value			=>	Frequencies::WEEKLY->label(),
						Frequencies::BI_WEEKLY->value		=>	Frequencies::BI_WEEKLY->label(),
						Frequencies::MONTHLY->value			=>	Frequencies::MONTHLY->label(),
						Frequencies::THREE_MONTHS->value	=>	Frequencies::THREE_MONTHS->label(),
						Frequencies::SIX_MONTHS->value		=>	Frequencies::SIX_MONTHS->label(),
						Frequencies::YEARLY->value			=>	Frequencies::YEARLY->label(),
						Frequencies::CUSTOM->value			=>	Frequencies::CUSTOM->label(),
					],
					'recurring_invoices.smart_credit_notes' => [
						0	=>	'Disabled',
						1	=>	'Enabled'
					],
					'recurring_invoices.payment_gateway' => $gateways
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
					'mark_paid_automatically'	=>	[
						[
							'type'			=>	'label',
							'highlight'		=>	'success',
							'text'			=>	'Yes',
							'value'			=>	1,
						],
						[
							'type'			=>	'label',
							'highlight'		=>	'error',
							'text'			=>	'No',
							'value'			=>	0,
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
					'frequency'	=>	[
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	Frequencies::DAILY->label(),
							'value'		=>	Frequencies::DAILY->value,
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	Frequencies::WEEKLY->label(),
							'value'		=>	Frequencies::WEEKLY->value,
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	Frequencies::BI_WEEKLY->label(),
							'value'		=>	Frequencies::BI_WEEKLY->value,
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	Frequencies::MONTHLY->label(),
							'value'		=>	Frequencies::MONTHLY->value,
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	Frequencies::THREE_MONTHS->label(),
							'value'		=>	Frequencies::THREE_MONTHS->value,
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	Frequencies::SIX_MONTHS->label(),
							'value'		=>	Frequencies::SIX_MONTHS->value,
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	Frequencies::YEARLY->label(),
							'value'		=>	Frequencies::YEARLY->value,
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	Frequencies::CUSTOM->label(),
							'value'		=>	Frequencies::CUSTOM->value,
						],
					],
					'status'	=>	[
						[
							'type'		=>	'label',
							'highlight'	=>	'info',
							'text'		=>	RecurringInvoiceStatus::DRAFT->label(),
							'value'		=>	RecurringInvoiceStatus::DRAFT->value,
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'success',
							'text'		=>	RecurringInvoiceStatus::SENT->label(),
							'value'		=>	RecurringInvoiceStatus::SENT->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'success',
							'text'		=>	RecurringInvoiceStatus::ACTIVE->label(),
							'value'		=>	RecurringInvoiceStatus::ACTIVE->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'error',
							'text'		=>	RecurringInvoiceStatus::PAUSED->label(),
							'value'		=>	RecurringInvoiceStatus::PAUSED->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'error',
							'text'		=>	RecurringInvoiceStatus::PENDING_APPROVAL->label(),
							'value'		=>	RecurringInvoiceStatus::PENDING_APPROVAL->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'error',
							'text'		=>	RecurringInvoiceStatus::CANCELLED->label(),
							'value'		=>	RecurringInvoiceStatus::CANCELLED->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'error',
							'text'		=>	RecurringInvoiceStatus::PAYMENT_FAILED->label(),
							'value'		=>	RecurringInvoiceStatus::PAYMENT_FAILED->value
						],
						[
							'type'		=>	'label',
							'highlight'	=>	'error',
							'text'		=>	RecurringInvoiceStatus::EXPIRED->label(),
							'value'		=>	RecurringInvoiceStatus::EXPIRED->value
						],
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

		return $this->easy_index->setType('recurring_invoice')->setCustomFieldClass(RecurringInvoicesCustomField::class)->setJoins($joins)->setExceptionClass(RecurringInvoiceException::class)->setRequest($request)->setDefaultColumns($default_columns)->setAdditionalSearchables([ /* map additional searchables here for deep joins */
			'c_code'			=>		'currencies.code',
			'full_name'			=>		'clients.full_name',
			'payment_type'		=>		'payment_types.payment_type'
		 ])->setRewrites($rewrites)->setModel(RecurringInvoice::class)->fetchIndex();

	}

	/**
	 * fetchRecurringInvoiceById function
	 *
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @param array $selects
	 * @return RecurringInvoice|null
	 */
	public function fetchRecurringInvoiceById(int $company_id, int $recurring_invoice_id, array $selects = ['*']) : ?RecurringInvoice {
		return $this->recurring_invoice_repository->fetchById($company_id, $recurring_invoice_id, $selects);
	}

	/**
	 * isLocked function
	 *
	 * @param integer $payment_gateway
	 * @param integer $status
	 * @return boolean
	 */
	private function isLocked(int $payment_gateway, int $status) : bool {

		if($status === RecurringInvoiceStatus::CANCELLED->value){
			return true;
		}

		if($payment_gateway === PaymentGateway::PAYPAL->value){

			if($status === RecurringInvoiceStatus::ACTIVE->value || $status === RecurringInvoiceStatus::PAUSED->value){
				return true;
			}

		}

		return false;

	}

	public function fetchRecurringInvoice(int $company_id, int $recurring_invoice_id) : array {

		$recurring_invoice = $this->recurring_invoice_repository->fetchWithJoin($company_id, $recurring_invoice_id);

		if(empty($recurring_invoice)){
			throw new RecurringInvoiceException('invalid recurring invoice id', 'invalid_invoice_id', config('global.error_code'));
		}
		
		// unset($recurring_invoice->pattern_matched);
		// unset($recurring_invoice->scan_chars);
		// unset($recurring_invoice->settings_snapshot);

		$custom_fields = $this->custom_fields->fetchCustomFieldValues($recurring_invoice_id, 'recurring_invoice', RecurringInvoiceCustomFieldValue::class);
		//$custom_fields = $this->custom_fields->fetchCustomFieldValues(6568, 'invoice', InvoiceCustomFieldValue::class);

		$rows_settings = $this->settings->setCompanyId((int) $company_id)->fetch()->InvoiceRowSettings();
		$items = $this->recurring_invoice_repository->fetchRecurringInvoiceItemsWithCustomCols((int) $company_id, (int) $recurring_invoice_id);

		$product_rows = $this->invoice_fetch_service->assembleProductRowsForEdit($company_id, null, $items, $rows_settings);

		$locked_message = 'You can not edit cancelled recurring invoice';

		$locked = $this->isLocked((int) $recurring_invoice->payment_gateway, (int) $recurring_invoice->status);

		if($locked){
			$locked_message = 'Due to limitations on PayPal\'s side you can not edit this recurring invoice. Cancel, delete and create a new recurring invoice.';
		}

		$recurring_invoice = $recurring_invoice->toArray();

		$next_invoice_on = Carbon::parse($recurring_invoice['next_invoice_on'])->clone()->timezone('UTC');
		$recurring_invoice['next_invoice_on'] = $next_invoice_on->toISOString();

		if((int) $recurring_invoice['payment_gateway'] !== PaymentGateway::NONE->value){
			$future_date = Carbon::now('UTC')->clone()->addHours(25);
			if($next_invoice_on->lt($future_date)){
				$recurring_invoice['next_invoice_on'] = $future_date->toISOString();
			}	
		}

		$show_custom = (int) $recurring_invoice['frequency'] === Frequencies::CUSTOM->value;

		$is_stripe_active = (int) $recurring_invoice['status'] === RecurringInvoiceStatus::ACTIVE->value && (int) $recurring_invoice['payment_gateway'] === PaymentGateway::STRIPE->value;

		return [
			'is_stripe_active'	=>	$is_stripe_active,
			'show_custom'		=>	$show_custom,
			'invoice'			=>	$recurring_invoice,
			'custom_fields' 	=> 	$custom_fields,
			'product_rows'		=>	$product_rows,
			'locked'			=>	$locked,
			'locked_client'		=>	(PaymentGateway::NONE->value !== (int) $recurring_invoice['payment_gateway']),
			'locked_message'	=>	$locked_message,
			'cancelled'			=>	((int) $recurring_invoice['status'] === (int) RecurringInvoiceStatus::CANCELLED->value)
		];
	}

	/**
	 * isStripeAllowed function
	 *
	 * @param RecurringInvoice $recurring_invoice
	 * @return boolean
	 */
	public function isStripeAllowed(RecurringInvoice $recurring_invoice) : bool {

		if((int) $recurring_invoice->payment_gateway === PaymentGateway::STRIPE->value){
			if((int) $recurring_invoice->status === RecurringInvoiceStatus::ACTIVE->value || (int) $recurring_invoice->status === RecurringInvoiceStatus::PAUSED->value){
				return true;
			}
		}

		return false;

	}

	/**
	 * updateStripeSubscriptionIfRequired function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @return boolean
	 */
	public function updateStripeSubscriptionIfRequired(Request $request, int $company_id, int $recurring_invoice_id) : bool {

		$recurring_invoice = $this->recurring_invoice_repository->fetchByIdWithCurrency($company_id, $recurring_invoice_id);
		
		if($this->isStripeAllowed($recurring_invoice)){
			
			$entry_data = $this->recurring_invoice_validation_service->isStripeEntryChanged($request, $company_id, $recurring_invoice);
			
			if($entry_data['changed']){
					
				$error_code = (int) config('global.error_code');

				$sub = $this->recurring_invoice_repository->fetchSubscriptionPlan($company_id, $recurring_invoice_id);

				$frequency = (int) Sanitize::input($request->input('settings.frequency'));
				$custom_frequency_days = (int) Sanitize::input($request->input('settings.custom_frequency_days'));

				try{

					
					$payment = new GatewaysPayment((int) $recurring_invoice->company_id);
					$context = new UpdateSubscription($sub->gateway_subscription_id, $entry_data['global_total'], $recurring_invoice->currency->code, $frequency, $custom_frequency_days);

					$anchor_date = null;
					
					$charge_now = (bool) Sanitize::input($request->input('settings.charge_now'));
					if(!$charge_now){
						
						$start_datetime = (string) Sanitize::input($request->input('settings.subscription_start_datetime'));
						
						$start = Carbon::parse($start_datetime, 'UTC')->utc();
						$minimum_start = Carbon::now('UTC')->addHours(24);

						if(!$start->lt($minimum_start)){
							$anchor_date = $start->timestamp;
						}

					}

					$payment->stripe()->setContext($context)->updateSubscription($charge_now, (int) $anchor_date);
					

				}catch(CardException $e){
					
					logger()->warning('Stripe card error', ['code' => $e->getStripeCode(), 'decline' => $e->getDeclineCode()]);
					throw new RecurringInvoiceException($e->getMessage(), 'card_error', $error_code, 2);

				}catch(InvalidRequestException $e){
					
					logger()->error('Stripe invalid request', ['message' => $e->getMessage(), 'param' => $e->getStripeParam()]);
					throw new RecurringInvoiceException($e->getMessage(), 'invalid_request', $error_code, 2);

				}catch(RateLimitException | ApiConnectionException $e){
					
					logger()->warning('Stripe transient error', ['message' => $e->getMessage()]);
					throw new RecurringInvoiceException('Payment service busy, try again', 'try_again', $error_code, 2);

				}catch(AuthenticationException $e){
					
					logger()->critical('Stripe auth failed', ['message' => $e->getMessage()]);
					throw new RecurringInvoiceException('Failed to authenticate', 'config_error', $error_code, 2);

				}catch(ApiErrorException $e){
					
					logger()->error('Stripe API error', ['message' => $e->getMessage(), 'request_id' => $e->getRequestId()]);
					throw new RecurringInvoiceException('Payment service error', 'stripe_error', $error_code, 2);

				}

			}
			

		}

		return true;
			

	}

	/**
	 * removeInvoiceFields function
	 *
	 * @param array $keys
	 * @param array $invoice_settings
	 * @return array
	 */
	private function removeInvoiceFields(array $keys, array $invoice_settings) : array {

		foreach($invoice_settings as $index => $record){
			
			if(!isset($record['mapped'])){
				continue;
			}

			if(is_string($record['mapped'])){
				continue;
			}

			foreach($record['mapped'] as $mapped){
				if(in_array($mapped, $keys)){
					unset($invoice_settings[$index]);
					break;
				}
			}
		}

		return array_values($invoice_settings);
	}

	/**
	 * fetchInvoiceView function
	 *
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @return array
	 */
	public function fetchInvoiceView(int $company_id, int $recurring_invoice_id) : array {

		$recurring_invoice = $this->recurring_invoice_repository->fetchRecurringInvoiceDataForSnapshot($recurring_invoice_id);

		$snapshot_string = str_ireplace('invoices_custom_field_id', 'recurring_invoices_custom_field_id', (string) $recurring_invoice->settings_snapshot);
		$snapshot_data = json_decode($snapshot_string, true);

		$clients_custom_field_values = $this->recurring_invoice_repository->fetchClientCustomFieldValuesForView($recurring_invoice->client_id);
		$company_additional_fields = $this->db->fetchAdditionalCompanyFields($company_id);
		
		$invoice_custom_field_values = $this->recurring_invoice_repository->fetchCustomFieldValuesOfRecurringInvoice((int) $recurring_invoice->id) ?? [];

		$default_company = $this->db->fetchDefaultCompanyById($company_id);
		$invoice_items = $this->recurring_invoice_repository->fetchItemsWithCustomCols($company_id, (int) $recurring_invoice->id);
		
		$snapshot_data['invoice_settings'] = $this->removeInvoiceFields(['invoice_number', 'invoice_date', 'due_date', 'balance_due'], $snapshot_data['invoice_settings']);
		$snapshot_data['total_field_settings'] = $this->removeInvoiceFields(['invoice_number', 'invoice_date', 'due_date', 'balance_due'], $snapshot_data['total_field_settings']);

		$snapshot = app(InvoiceSnapshot::class)
						->setCompanyId($company_id, false)
						->setInvoiceId((int) $recurring_invoice->id, $recurring_invoice, false)
						->setTimezone($recurring_invoice->timezone)
						->setLogoSnapsot($snapshot_data['company_logo'])
						->setGeneralSettings($snapshot_data['general_settings'])
						->setClientSnapshot($snapshot_data['client_settings'], $clients_custom_field_values)
						->setCompanySnapshot($snapshot_data['company_settings'], $company_additional_fields)
						->setInvoiceSnapshot($snapshot_data['invoice_settings'], $invoice_custom_field_values, $default_company, $snapshot_data['product_column_settings'], $invoice_items)
						->setInvoiceRowsSnapshot($snapshot_data['product_column_settings'], $invoice_items)
						->setTotalsSnapshot($snapshot_data['total_field_settings'])
						->setTermsSnapshot()
						->output();

		$next_invoice_on = $recurring_invoice->next_invoice_on ?? null;
		if($next_invoice_on){
			$next_invoice_on = Carbon::parse($next_invoice_on, 'UTC')->toISOString();
		}

		$data = [
			'frequency' 					=> Frequencies::getLabelByValue((int) $recurring_invoice->frequency),
			'payment_type' 					=> $recurring_invoice->payment_type->payment_type ?? '',
			'send_invoice_generation_email' => $recurring_invoice->send_invoice_email,
			'mark_paid' 					=> $recurring_invoice->mark_paid_automatically,
			'next_invoice_on' 				=> $next_invoice_on,
		];

		return [
			'snapshot'			=>	$snapshot,
			'recurring_invoice'	=>	$data
		];

	}

	/**
	 * validatePause function
	 *
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @return boolean
	 */
	public function validatePause(int $company_id, int $recurring_invoice_id) : bool {
		return $this->recurring_invoice_validation_service->validatePause($company_id, $recurring_invoice_id);
	}

	/**
	 * validateActivation function
	 *
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @return boolean
	 */
	public function validateActivation(int $company_id, int $recurring_invoice_id) : bool {
		return $this->recurring_invoice_validation_service->validateActivation($company_id, $recurring_invoice_id);
	}

	/**
	 * validateCancellation function
	 *
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @return boolean
	 */
	public function validateCancellation(int $company_id, int $recurring_invoice_id) : bool {
		return $this->recurring_invoice_validation_service->validateCancellation($company_id, $recurring_invoice_id);
	}

	/**
	 * validateDeletion function
	 *
	 * @param integer $company_id
	 * @param array $recurring_invoice_ids
	 * @return boolean
	 */
	public function validateDeletion(int $company_id, array $recurring_invoice_ids) : bool {
		return $this->recurring_invoice_validation_service->validateDeletion($company_id, $recurring_invoice_ids);
	}

	/**
	 * findSubscriptionPlan function
	 *
	 * @param integer $payment_gateway
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @return SubscriptionPlan|null
	 */
	private function findSubscriptionPlan(int $payment_gateway, int $company_id, int $recurring_invoice_id) : ?SubscriptionPlan {

		$sub_plan = null;
		if($payment_gateway !== PaymentGateway::NONE->value){
			$sub_plan = $this->recurring_invoice_repository->fetchSubscriptionPlan($company_id, $recurring_invoice_id);
			if(!$sub_plan){
				throw new RecurringInvoiceException("No subscritpion plan found", "no_sub_plan", (int) config('global.error_code'));
			}
		}

		return $sub_plan;

	}

	/**
	 * handleSubscription function
	 *
	 * @param integer $company_id
	 * @param integer $recurring_invoice_id
	 * @return array
	 */
	public function handleSubscription(int $company_id, int $recurring_invoice_id, string $type) : array {

		$recurring_invoice = $this->recurring_invoice_repository->fetchByIdWithCurrency($company_id, $recurring_invoice_id);

		$payment_gateway = (int) $recurring_invoice->payment_gateway;

		$sub_plan = $this->findSubscriptionPlan($payment_gateway, $company_id, $recurring_invoice_id);

		$status_text = '';
		$status_value = '';
		$highlight = '';

		$allow_gateway_call = true;

		if($type === 'pause'){
			
			$status_text = RecurringInvoiceStatus::PAUSED->label();
			$status_value = RecurringInvoiceStatus::PAUSED->value;
			$highlight = 'error';

		}else if($type === 'start'){

			$status_text = RecurringInvoiceStatus::ACTIVE->label();
			$status_value = RecurringInvoiceStatus::ACTIVE->value;
			$highlight = 'success';

		}else if($type === 'cancel'){

			$status_text = RecurringInvoiceStatus::CANCELLED->label();
			$status_value = RecurringInvoiceStatus::CANCELLED->value;
			$highlight = 'error';

			$allow_gateway_status_array = [
				RecurringInvoiceStatus::ACTIVE->value,
				RecurringInvoiceStatus::PAUSED->value,
				RecurringInvoiceStatus::PAYMENT_FAILED->value,
			];

			$allow_gateway_call = (bool) in_array((int) $recurring_invoice->status, $allow_gateway_status_array);

		}

		try{

			$next_invoice_on = null;

			if($allow_gateway_call){

				$payment = new GatewaysPayment((int) $company_id);

				

				if($payment_gateway === PaymentGateway::PAYPAL->value){

					$paypal = $payment->paypal((string) $recurring_invoice->currency->code);

					if($type === 'pause'){
						$paypal->pauseSubscription((string) $sub_plan->gateway_subscription_id);
					}else if($type === 'start'){
						$details = $paypal->activateSubscription((string) $sub_plan->gateway_subscription_id);
						$next_invoice_on = Carbon::parse($details['next_invoice_on'], 'UTC');
					}else if($type === 'cancel'){
						$paypal->cancelSubscription((string) $sub_plan->gateway_subscription_id);
					}

				}else if($payment_gateway === PaymentGateway::STRIPE->value){
					
					$stripe = $payment->stripe();

					if($type === 'pause'){
						$stripe->pauseSubscription((string) $sub_plan->gateway_subscription_id);
					}else if($type === 'start'){
						$details = $stripe->activateSubscription((string) $sub_plan->gateway_subscription_id);
						$next_invoice_on = Carbon::parse($details['next_invoice_on'], 'UTC');
					}else if($type === 'cancel'){
						$stripe->cancelSubscription((string) $sub_plan->gateway_subscription_id);
					}


				}

			}

			if($payment_gateway === PaymentGateway::NONE->value && $type === 'start'){
				//TODO:calculate for none.
				//TODO: BUG FIX FOR RECURRING INVOICES FOR NEXT INVOICE ON WITH "NONE" PAYMENT GATEWAY.
				$next_invoice_on = $this->update_next_invoice_on->nextInvoiceOn(Carbon::parse($recurring_invoice->next_invoice_on, 'UTC'), (int) $recurring_invoice->frequency, (int) $recurring_invoice->custom_frequency_days);
			}

			$iso_date = null;
			if($next_invoice_on){
				$iso_date = $next_invoice_on->toISOString();
				$next_invoice_on = $next_invoice_on->format('Y-m-d H:i:s');
			}

			
			$this->recurring_invoice_repository->updateStatusAndNextDate($recurring_invoice, $status_value, $next_invoice_on);

		}catch (Exception $e){

			throw new RecurringInvoiceException("Unable to update subscription on the gateway", "update_failed_gateway", (int) config('global.error_code'));

		}

		return [
			'status_text'	=>	$status_text,
			'status_value'	=>	$status_value,
			'highlight'		=>	$highlight,
			'iso_date'		=>	$iso_date
		];

	}

	/**
	 * delete function
	 *
	 * @param integer $company_id
	 * @param array $recurring_invoice_ids
	 * @return void
	 */
	public function delete(int $company_id, array $recurring_invoice_ids) : void {
		$this->recurring_invoice_repository->deleteRecurringInvoices($company_id, $recurring_invoice_ids);
	}

}