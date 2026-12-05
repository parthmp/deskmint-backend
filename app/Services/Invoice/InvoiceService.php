<?php

namespace App\Services\Invoice;

use App\Enums\Refunds\RefundStatus;
use App\Helpers\General;
use App\Jobs\GenerateInvoiceSnapshotJob;
use App\Models\Invoice;
use App\Modules\ApplyUnapply\Common\Traits\ApplyUnapplyCommon;
use App\Modules\CreditNotes\Jobs\NormalizeItemsJob;
use App\Modules\DataTable\Requests\DataTableRequest;
use App\Modules\InvoiceGeneration\InvoiceDBOperations;
use App\Modules\InvoiceGeneration\InvoiceEmailContent;
use App\Modules\InvoiceGeneration\InvoiceGenerator;
use App\Modules\InvoiceGeneration\InvoiceSnapshot;
use App\Modules\Payment\Enums\InvoiceStatus;
use App\Repositories\Client\ClientRepository;
use App\Repositories\Credit\CreditRepository;
use App\Repositories\Invoice\InvoiceRepository;
use App\Repositories\Payment\PaymentRepository;
use App\Repositories\Product\ProductRepository;
use App\Services\Invoice\Exceptions\InvoiceException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;


class InvoiceService{

	use ApplyUnapplyCommon;

	public function __construct(
		private InvoiceFetchService $invoice_fetch_service,
		private ClientRepository $client_repository,
		private ProductRepository $product_repository,
		private InvoiceValidationService $invoice_validation_service,
		private InvoiceSaveService  $invoice_save_service,
		private InvoiceRepository $invoice_repository,
		private InvoiceDBOperations $invoice_db_operations,
		private CreditRepository $credit_repository,
		private PaymentRepository $payment_repository,
		private InvoiceRefundService $invoice_refund_service
	){}

	/**
	 * searchClientByName function
	 *
	 * @param integer $company_id
	 * @param string $search_term
	 * @return array
	 */
	public function searchClientByName(int $company_id, string $search_term) : array {
		return $this->client_repository->searchByName($company_id, $search_term);
	}

	/**
	 * validateInvoiceDetails function
	 *
	 * @param Request $request
	 * @return bool
	 */
	// public function validateInvoiceDetails(Request $request) : bool {
	// 	//return $this->invoice_validation_service->validateInvoiceDetails($request);
	// }

	/**
	 * validateInvoiceSettings function
	 *
	 * @param Request $request
	 * @return boolean
	 */
	// public function validateInvoiceSettings(Request $request) : bool {
	// 	//return $this->invoice_validation_service->validateInvoiceSettings($request);
	// }

	/**
	 * ifSubmittedFieldsAreSameAsDefined function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @return boolean
	 */
	// public function ifSubmittedFieldsAreSameAsDefined(Request $request, int $company_id) : bool {
	// 	//return $this->invoice_validation_service->ifSubmittedFieldsAreSameAsDefined($request, $company_id);
	// }

	/**
	 * validateAllForInvoice function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @return mixed
	 */
	public function validateAllForInvoice(Request $request, int $company_id, int $invoice_id = 0){
		return $this->invoice_validation_service->validateAllForInvoice($request, $company_id, $invoice_id);
	}
	
	/**
	 * fetchInitialData function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @return array
	 */
	public function fetchInitialData(Request $request, int $company_id) : array {
		return $this->invoice_fetch_service->fetchInitialData($request, $company_id);
	}

	/**
	 * searchProductsByName function
	 *
	 * @param integer $company_id
	 * @param string $search_term
	 * @return array
	 */
	public function searchProductsByName(int $company_id, string $search_term) : array {
		return $this->product_repository->searchByName($company_id, $search_term);
	}

	/**
	 * save function
	 *
	 * @param Request $request
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return integer
	 */
	public function save(Request $request, int $company_id, int $invoice_id = 0) : int {
		
		$invoice_id = $this->invoice_save_service->save($request, $company_id, $invoice_id);

		//normalize items for credit notes
		NormalizeItemsJob::dispatch((int) $company_id, [$invoice_id]);

		return $invoice_id;

	}

	/**
	 * generateInvoice function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return void
	 */
	public function generateInvoice(int $company_id, int $invoice_id) : void {
		
		$invoice_generator = app(InvoiceGenerator::class)->setCompanyId((int) $company_id)->setInvoiceId((int) $invoice_id)->exec();
		$invoice_generator = $invoice_generator->generatePDF(save:true, add_random:false);

		$xml_on = $this->invoice_repository->ifEInvoiceIsOn($invoice_id);

		if($xml_on){
			$invoice_generator = $invoice_generator->generateEInvoice();
		}
		
		$filename = $invoice_generator->getFilename();
		$this->invoice_repository->updateInvoiceFiles((int) $invoice_id, $filename.'.pdf', ($xml_on) ? $filename.'.xml' : '');
		
	}

	/**
	 * fetchIndex function
	 *
	 * @param Request $request
	 * @param string $segment
	 * @return array
	 */
	public function fetchIndex(DataTableRequest $request, string $segment) : array {
		return $this->invoice_fetch_service->fetchIndex($request, $segment);
	}

	/**
	 * fetchInvoice function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchInvoice(int $company_id, int $invoice_id) : array {
		return $this->invoice_fetch_service->fetchInvoice($company_id, $invoice_id);
	}

	/**
	 * ifInvoiceExists function
	 *
	 * @param integer $invoice_id
	 * @param integer $company_id
	 * @return boolean
	 */
	public function ifInvoiceExists(int $invoice_id, int $company_id) : bool {
		$invoice = $this->invoice_repository->fetchInvoiceObjById($invoice_id, $company_id);
		return ($invoice) ? true : false;

	}

	/**
	 * deleteInvoices function
	 *
	 * @param array $ids
	 * @return boolean
	 */
	public function deleteInvoices(array $ids) : bool {

		if(empty($ids)){
			throw new InvoiceException('No valid IDs provided', 'invalid_ids', config('global.error_code'));
		}

		foreach($ids as $id){
			if(!is_numeric($id)){
				throw new InvoiceException('All IDs must be numeric', 'non_numeric', config('global.error_code'));
			}
		}

		if($this->invoice_repository->ifInvoiceLockedMultiple($ids)){
			throw new InvoiceException('One or more invoices has payment attached, unable to delete.', 'unable_to_delete_payment_attached', config('global.error_code'));
		}

		if($this->invoice_repository->ifInvoiceLockedMultipleCancelled($ids)){
			throw new InvoiceException('One or more invoices has been cancelled, unable to delete.', 'unable_to_delete_cancelled', config('global.error_code'));
		}

		try{

			$flat_table = 'invoices_flat';

			$this->invoice_repository->deleteRecordsByInvoiceIds($flat_table, $ids);
			
			return true;

		}catch(Exception $e){
			throw new InvoiceException('Something went wrong', 'something_wrong', 500);
		}
		
	}

	/**
	 * fetchSnapshot function
	 *
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchSnapshot(int $invoice_id) : array {
		return $this->invoice_fetch_service->fetchSnapshot($invoice_id);
	}

	/**
	 * getDataForSendingInvoice function
	 *
	 * @param integer $invoice_id
	 * @return array
	 */
	public function getDataForSendingInvoice(int $invoice_id, bool $reminder_content = false) : array {

		$invoice = $this->invoice_repository->fetchInvoiceWithClientAndCurrency($invoice_id);
		$this->invoice_db_operations = $this->invoice_db_operations->setCompanyId($invoice->company_id)->setInvoiceId($invoice->id)->execRequiredSettings();
		$content = $this->invoice_db_operations->fetchInvoiceEmailContentSettings();
		//$content = $this->invoice_db_operations->fetchEmailContentSettings();
		
		if(isset($content['settings_json'])){
			$email_json = json_decode($content['settings_json'], true);
		}else{
			$email_json = $content;
		}
		
		if($reminder_content){ //for reminder email
			return ['invoice' => $invoice, 'content' => $email_json['email_content_reminder']];
		}

		return ['invoice' => $invoice, 'content' => $email_json['email_content_invoice']];

	}

	/**
	 * prepareEmailData function
	 *
	 * @param integer $invoice_id
	 * @param boolean $reminder_content
	 * @return array
	 */
	public function prepareEmailData(int $invoice_id, bool $reminder_content = false) : array {
		
		$data = $this->getDataForSendingInvoice($invoice_id, $reminder_content);

		$content_class = new InvoiceEmailContent();
		return $content_class->setDisk(INVOICES_DISK)->setInvoice($data['invoice'])->setInvoiceContent($data['content'])->getContent();

	}

	/**
	 * fetchInvoiceById function
	 *
	 * @param integer $invoice_id
	 * @param integer $company_id
	 * @param array $selects
	 * @return Invoice|null
	 */
	public function fetchInvoiceById(int $invoice_id, int $company_id, array $selects = ['*']) : ?Invoice {
		return $this->invoice_repository->fetchInvoiceObjById($invoice_id, $company_id, $selects);
	}

	/**
	 * updateInvoiceStatus function
	 *
	 * @param integer $invoice_id
	 * @param integer $status
	 * @return boolean
	 */
	public function updateInvoiceStatus(int $invoice_id, int $status) : bool {
		return $this->invoice_repository->updateInvoiceStatus($invoice_id, $status);
	}

	/**
	 * markInvoiceSent function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return boolean
	 */
	public function markInvoiceSent(int $company_id, int $invoice_id) : bool {
		return $this->invoice_repository->markInvoiceSent($company_id, $invoice_id);
	}

	/**
	 * addCreditForInvoice function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param string $amount
	 * @param string $uuid
	 * @return boolean
	 */
	public function addCreditForInvoice(int $company_id, int $invoice_id, string $amount, string $uuid) : bool {

		$credit = $this->invoice_repository->addCredit($company_id, $invoice_id, $amount, $uuid);
		$credit = $this->invoice_repository->overwriteCreditForAmount($credit, $amount);
		return $this->invoice_repository->addLedgerEntry($company_id, $invoice_id, $credit->id, $amount, 'credit');

	}

	/**
	 * addPaymentForInvoice function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param string $amount
	 * @param integer $payment_type
	 * @param string $uuid
	 * @return boolean
	 */
	public function addPaymentForInvoice(int $company_id, int $invoice_id, string $amount, int $payment_type, string $uuid) : bool {

		$payment = $this->invoice_repository->addPayment($company_id, $invoice_id, $amount, $payment_type, $uuid, null);
		$payment = $this->invoice_repository->overwritePaymentForAmount($payment, $amount);
		return $this->invoice_repository->addLedgerEntry($company_id, $invoice_id, $payment->id, $amount, 'payment');

	}

	/**
	 * addCreditOrPaymentForInvoice function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param string $amount
	 * @param integer $payment_type
	 * @param string $type
	 * @return array
	 */
	public function addCreditOrPaymentForInvoice(int $company_id, int $invoice_id, string $amount, int $payment_type, string $uuid, string $type = 'credit') : array {
		
		return DB::transaction(function() use ($company_id, $invoice_id, $amount, $payment_type, $type, $uuid) {
			if($type === 'credit'){
				$this->addCreditForInvoice($company_id, $invoice_id, $amount, $uuid);
			}else if($type === 'payment'){
				$this->addPaymentForInvoice($company_id, $invoice_id, $amount, $payment_type, $uuid);
			}else{
				throw new InvoiceException('Invalid type provided', 'invalid_type', (int) config('global.error_code'));
			}
			//update invoice here
			$data = $this->modifyInvoiceForAmount($company_id, $invoice_id);

			DB::afterCommit(function() use ($company_id, $invoice_id) {
				GenerateInvoiceSnapshotJob::dispatch($company_id, $invoice_id, true, false);
			});

			return $data;

		});

	}

	/**
	 * modifyInvoiceForAmount function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function modifyInvoiceForAmount(int $company_id, int $invoice_id) : array {
		
		$leger_entries = $this->invoice_repository->fetchLedgerEntriesOfInvoice($company_id, $invoice_id);

		$so_far_applied_to_invoice = BigDecimal::of(0);

		foreach($leger_entries as $entry){
			$so_far_applied_to_invoice = $so_far_applied_to_invoice->plus($entry['total_applied']);
		}

		$invoice = $this->invoice_repository->fetchFullInvoiceData($company_id, $invoice_id);

		$status = InvoiceStatus::DRAFT->value;
		if($invoice->sent_at !== null || (int) $invoice->reminders_sent > 0){
			$status = InvoiceStatus::SENT->value;
		}
		
		$total = BigDecimal::of($invoice->total);

		if($so_far_applied_to_invoice->isEqualTo($total)){
			$status = InvoiceStatus::PAID->value;
		}else if($so_far_applied_to_invoice->isLessThan($total) && $so_far_applied_to_invoice->isGreaterThan(BigDecimal::of(0))){
			$status = InvoiceStatus::PARTIALLY_PAID->value;
		}

		
		
		$balance_due = $total->minus($so_far_applied_to_invoice);

		$refund_status = General::getRefundStatusForInvoice($total, $balance_due, BigDecimal::of($invoice->refunded_amount));
		
		$balance_due = $balance_due->toScale(2, RoundingMode::HalfUp)->__toString();


		$this->invoice_repository->updateInvoiceStatusAndAmount($invoice, $status, $refund_status, $balance_due);

		$highlight = 'info';

		if($status === InvoiceStatus::SENT->value || $status === InvoiceStatus::PARTIALLY_PAID->value || $status === InvoiceStatus::PAID->value){
			$highlight = 'success';
		}

		$refund_highlight = 'info';

		if((int) $refund_status !== RefundStatus::NONE->value){
			$refund_highlight = 'error';
		}

		return [
			'highlight'				=>	$highlight,
			'refund_highlight'		=>	$refund_highlight,
			'status'				=>	$status,
			'refund_status'			=>	$refund_status,
			'balance_due'			=>	$balance_due,
			'status_text'			=>	InvoiceStatus::getInvoiceStatusLabel($status),
			'refund_status_text'	=>	RefundStatus::getRefundStatusLabel($refund_status)
		];

	}

	/**
	 * validatePaymentType function
	 *
	 * @param integer $payment_type
	 * @return void
	 */
	public function validatePaymentType(int $payment_type) : void {
		if(!$this->invoice_repository->ifPaymentTypeExists($payment_type)){
			throw new InvoiceException('Invalid payment type provided', 'invalid_payment_type', (int) config('global.error_code'));
		}
	}

	//starts apply unapply credit features.

	

	/**
	 * ifCreditNumberExists function
	 *
	 * @param integer $company_id
	 * @param string $credit_number
	 * @param integer|null $ignore_id
	 * @return boolean
	 */
	public function ifCreditNumberExists(int $company_id, string $credit_number, ?int $ignore_id = null) : bool {

		if($this->credit_repository->ifCreditNumberExists($company_id, $credit_number, $ignore_id)){
			throw new InvoiceException('Credit number already exists', 'already_exists_cn', (int) config('global.error_code'));
		}

		return false;

	}

	/**
	 * ifPaymentNumberExists function
	 *
	 * @param integer $company_id
	 * @param string $payment_number
	 * @param integer|null $ignore_id
	 * @return boolean
	 */
	public function ifPaymentNumberExists(int $company_id, string $payment_number, ?int $ignore_id = null) : bool {

		if($this->payment_repository->ifPaymentNumberExists($company_id, $payment_number, $ignore_id)){
			throw new InvoiceException('Payment number already exists', 'already_exists_pn', (int) config('global.error_code'));
		}

		return false;

	}

	/**
	 * validateArchiveRequest function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @return boolean
	 */
	private function validateArchiveRequest(int $company_id, array $ids) : bool {

		$counted = $this->invoice_repository->fetchInvoiceCountByIds($company_id, $ids);
		return (int) $counted === (int) count($ids);

	}

	/**
	 * changeArchiveStatus function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @param integer $archived_status
	 * @return void
	 */
	public function changeArchiveStatus(int $company_id, array $ids, int $archived_status) : void {
		
		$ids = array_values(array_unique($ids));

		if(!$this->validateArchiveRequest($company_id, $ids)){
			throw new InvoiceException('Invalid invoices provided', 'invalid_ids', (int) config('global.error_code'));
		}

		$this->invoice_repository->changeArchivedStatus($company_id, $ids, $archived_status);

	}

	/**
	 * fetchInvoiceLedger function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchInvoiceLedger(int $company_id, int $invoice_id) : array {
		return $this->invoice_fetch_service->fetchInvoiceLedger($company_id, $invoice_id);
	}

	/**
	 * generateSnapshot function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return void
	 */
	public function generateSnapshot(int $company_id, int $invoice_id) : void {

		$invoice = $this->invoice_repository->fetchInvoiceData($company_id, $invoice_id, ['timezone']);

		$snapshot = app(InvoiceSnapshot::class)
							->setCompanyId($company_id)
							->setInvoiceId($invoice_id)
							->setTimezone((string) $invoice->timezone)
							->setLogoSnapsot()
							->setGeneralSettings()
							->setClientSnapshot()
							->setCompanySnapshot()
							->setInvoiceSnapshot()
							->setInvoiceRowsSnapshot()
							->setTotalsSnapshot()
							->setTermsSnapshot()
							->output();

		$this->invoice_repository->updateInvoiceSnapshot($invoice_id, $snapshot);

	}


	/**
	 * refundsFetchInit function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function refundsFetchInit(int $company_id, int $invoice_id) : array {
		return $this->invoice_refund_service->refundsFetchInit($company_id, $invoice_id);
	}

	

	/**
	 * refundsFetchDropdownOptions function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function refundsFetchDropdownOptions(int $company_id, int $invoice_id) : array {
		return $this->invoice_refund_service->refundsFetchDropdownOptions($company_id, $invoice_id);
	}

	/**
	 * fetchAllRefunds function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchAllRefunds(int $company_id, int $invoice_id) : array {
		return $this->invoice_refund_service->fetchAllRefunds($company_id, $invoice_id);
	}

	/**
	 * validateIssueRefunds function
	 *
	 * @param Request $request
	 * @return boolean
	 */
	public function validateIssueRefunds(Request $request) : bool {
		return $this->invoice_validation_service->validateIssueRefunds($request);
	}


	/**
	 * issueRefunds function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param boolean $full_refund
	 * @param array $refund_entries
	 * @param boolean $send_email
	 * @param boolean $make_api_calls
	 * @return void
	 */
	public function issueRefunds(int $company_id, int $invoice_id, bool $full_refund, array $refund_entries, bool $send_email, bool $make_api_calls) : void {
		$this->invoice_refund_service->issueRefunds($company_id, $invoice_id, $full_refund, $refund_entries, null, $send_email, $make_api_calls);
	}

}