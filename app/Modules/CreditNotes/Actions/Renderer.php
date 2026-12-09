<?php

namespace App\Modules\CreditNotes\Actions;

use App\Models\CreditNote;
use App\Models\Invoice;
use App\Modules\CreditNotes\Actions\ItemsTransformer;
use App\Modules\CreditNotes\Actions\PoolCreator;
use App\Modules\CreditNotes\Actions\ProRataCreator;
use App\Modules\CreditNotes\DB\DB;
use App\Modules\CreditNotes\Exceptions\CreditNoteException;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class Renderer {

	private int $invoice_id;
	private int $company_id;
	private array $snapshot = [];
	private string $html = '';
	private ?array $items = null;
	private Invoice $invoice;
	private array $credit_note_snapshot = [
		'logo_storage_path' 	=> '',
		'items'					=>	[],
		'settings'				=>	[],
		'client'				=>	[],
		'company'				=>	[],
		'credit_note_details'	=>	[],
		'totals'				=>	[],
	];
	
	public function __construct(
		private DB $db
	){}


	/**
	 * setInvoiceId function
	 *
	 * @param integer $invoice_id
	 * @return self
	 */
	public function setInvoiceId(int $invoice_id) : self {
		$this->invoice_id = $invoice_id;
		return $this;
	}

	/**
	 * fetchInvoice function
	 *
	 * @return Invoice
	 */
	private function fetchInvoice() : Invoice {
		return $this->db->fetchInvoiceWithCurrency($this->company_id, $this->invoice_id, ['id', 'currency_id', 'invoice_number']);
	}

	/**
	 * setCompanyId function
	 *
	 * @param integer $company_id
	 * @return self
	 */
	public function setCompanyId(int $company_id) : self {
		$this->company_id = $company_id;
		return $this;
	}

	/**
	 * setItems function
	 *
	 * @param array $items
	 * @return self
	 */
	public function setItems(array $items) : self {
		$this->items = $items;
		$this->credit_note_snapshot['items'] = $items;
		return $this;
	}

	/**
	 * getHtml function
	 *
	 * @return string
	 */
	public function getHtml() : string {
		return $this->html;
	}

	/**
	 * snapshot function
	 *
	 * @return self
	 */
	private function snapshot() : self {
		$snapshot = $this->db->fetchInvoiceSnapshot($this->invoice_id);
		$this->snapshot = $snapshot->snapshot;
		return $this;
	}

	/**
	 * fetchTemplateContents function
	 *
	 * @return self
	 */
	private function fetchTemplateContents() : self {
		
		$template = $this->snapshot['general']['template'] ?? null;

		if(!$template){
			throw new CreditNoteException("template $template not set");
		}

		$template_name = strtolower($template.'.html');

		try{
			$this->html = Storage::disk('invoice_templates')->get($template_name);
		}catch(Exception $e){
			Log::error("Unable to read file : {template_name}", ['template_name' => $template_name]);
			throw new CreditNoteException("template $template does not exist");
		}

		return $this;
		
	}

	/**
	 * renderLogo function
	 *
	 * @return self
	 */
	private function renderLogo() : self {

		try{

			$storage_path = storage_path('app/public/logos/'.$this->snapshot['meta']['company_id'].'/'.$this->snapshot['logo']);
			$encoded = base64_encode(file_get_contents($storage_path));
			$mime = mime_content_type($storage_path);
			$logo = '<img width="'.$this->snapshot['general']['logo_size'].'" src="data:'.$mime.';base64, '.$encoded.'">';

			$this->credit_note_snapshot['logo_storage_path'] = $storage_path;
			
			$this->html = str_ireplace('{{$render_logo}}', $logo, $this->html);
			
		}catch(Exception $e){

			$this->html = str_ireplace('{{$render_logo}}', '', $this->html);

		}

		$this->html = str_ireplace('{{$type_title}}', 'Credit Note', $this->html);

		return $this;

	}

	/**
	 * modifyThemeColors function
	 *
	 * @return self
	 */
	private function modifyThemeColors() : self {

		$primary = $this->snapshot['general']['primary_color'];	

		$secondary = $this->snapshot['general']['secondary_color'];

		$this->credit_note_snapshot['settings']['theme'] = [
			'primary'	=>	$primary,
			'secondary'	=>	$secondary,
		];

		$this->html = str_ireplace('{{$render_primary_color}}', $primary, $this->html);
		$this->html = str_ireplace('{{$render_secondary_color}}', $secondary, $this->html);

		return $this;
	}

	/**
	 * modifyFontSize function
	 *
	 * @return self
	 */
	private function modifyFontSize() : self {

		$font = (int) $this->snapshot['general']['font_size'];
			
		$font_inc = $font + 2;

		$this->credit_note_snapshot['settings']['fonts'] = [
			'font_size'		=>	$font.'px',
			'font_size_inc'	=>	$font_inc.'px'
		];

		$this->html = str_ireplace('{{$render_font_size}}', $font.'px', $this->html);
		$this->html = str_ireplace('{{$render_font_size_inc}}', $font_inc.'px', $this->html);

		return $this;
	}

	/**
	 * renderClientDetails function
	 *
	 * @return self
	 */
	private function renderClientDetails() : self {

		$client_details_html = '';

		$this->credit_note_snapshot['client'] = $this->snapshot['client'];

		foreach($this->snapshot['client'] as $field){

			$client_details_html .= '<p class="'.strtolower(str_ireplace('#', 'number', str_ireplace(' ', '_', $field['text']))).'">';

			//if(strtolower($field['text']) === 'phone' || strtolower($field['text']) === 'gst/tax #' || strtolower($field['text']) === 'website'){
				$client_details_html .= $field['text'].' : '.$field['value'];
			//}else{
			//	$client_details_html .= ' '.$field['value'];
			//}

			$client_details_html .= '</p>';
			
		}

		$this->html = str_ireplace('{{$render_client_details}}', $client_details_html, $this->html);

		return $this;

	}

	/**
	 * renderCompanyDetails function
	 *
	 * @return self
	 */
	private function renderCompanyDetails() : self {

		$company_details_html = '';

		$this->credit_note_snapshot['company'] = $this->snapshot['company'];

		foreach($this->snapshot['company'] as $field){

			$company_details_html .= '<p class="'.strtolower(str_ireplace('#', 'number', str_ireplace(' ', '_', $field['text']))).'">';

			//if(strtolower($field['text']) === 'phone' || strtolower($field['text']) === 'GST - VAT number'){
				$company_details_html .= $field['text'].' : '.$field['value'];
			// }else{
			// 	$company_details_html .= ' '.$field['value'];
			// }

			$company_details_html .= '</p>';

		}

		$this->html = str_ireplace('{{$render_company_details}}', $company_details_html, $this->html);

		return $this;

	}

	/**
	 * getCreditNoteNumber function
	 *
	 * @param CreditNote|null $credit_note
	 * @return string
	 */
	private function getCreditNoteNumber(?CreditNote $credit_note) : string {

		$prefix = config('global.credit_note_number_prefix');

		if(!$credit_note){
			return $prefix.'1';
		}

		$inc = (int) $credit_note->per_company_inc;

		$inc++;

		$this->credit_note_snapshot['credit_note_details']['per_company_inc'] = $inc;

		return $prefix.$inc;
	}

	/**
	 * rendeCreditNoteDetails function
	 *
	 * @return self
	 */
	private function rendeCreditNoteDetails() : self {

		$credit_note_details = '';

		$last_credit_note = $this->db->getLastCreditNote($this->company_id);

		$credit_note_number = $this->getCreditNoteNumber($last_credit_note);

		$today = now()->setTimezone((string) $this->snapshot['meta']['timezone']);

		$credit_note_details .= '<p class="invoice_number">Credit note #: '.$credit_note_number.'</p>';
		$credit_note_details .= '<p class="invoice_number">Ref invoice #: '.$this->invoice->invoice_number.'</p>';
		$credit_note_details .= '<p class="date">Date: '.$today->format('d-M-Y').'</p>';
		$credit_note_details .= '<p class="date">Total: '.$this->items['totals']['total'].' '.$this->invoice->currency->code.'</p>';

		$this->credit_note_snapshot['credit_note_details'] = [
			'credit_note_number'	=>	$credit_note_number,
			'ref_invoice_number'	=>	$this->invoice->invoice_number,
			'date'					=>	$today->format('Y-m-d H:i:s'),
			'total'					=>	$this->items['totals']['total'],
			'currency_code'			=>	$this->invoice->currency->code,
		];

		$this->html = str_ireplace('{{$render_invoice_details}}', $credit_note_details, $this->html);

		return $this;

	}

	/**
	 * renderItemRows function
	 *
	 * @return self
	 */
	private function renderItemRows() : self {

		$html = '';

		$html .= '<tr>';

		foreach($this->items['headers'] as $header){
			$html .= '<th>'.$header.'</th>';
		}

		$html .= '</tr>';
		
		foreach($this->items['rows'] as $row){

			$html .= '<tr>';

			foreach($row['elements'] as $ele){
				$html .= '<td>'.$ele.'</td>';
			}

			$html .= '</tr>';

		}

		$this->html = str_ireplace('{{$render_product_rows}}', $html, $this->html);

		return $this;

	}

	/**
	 * renderTotals function
	 *
	 * @return self
	 */
	private function renderTotals() : self {

		$html = '';

		$html .= '<p class="total_fields">Subtotal: '.$this->items['totals']['subtotal'].' '.$this->invoice->currency->code.'</p>';
		$html .= '<p class="total_fields">Total Taxs: '.$this->items['totals']['tax_amount'].' '.$this->invoice->currency->code.'</p>';
		$html .= '<p class="total_fields">Total: '.$this->items['totals']['total'].' '.$this->invoice->currency->code.'</p>';

		$this->html = str_ireplace('{{$render_total_fields}}', $html, $this->html);

		$this->html = str_ireplace('{{$render_terms}}', '', $this->html);
		$this->html = str_ireplace('{{$render_footer}}', '', $this->html);
		$this->html = str_ireplace('Status : {{$invoice_status}}', '', $this->html);

		$this->credit_note_snapshot['totals'] = $this->items['totals'];

		return $this;

	}

	/**
	 * getCreditNoteSnapshot function
	 *
	 * @return array
	 */
	public function getCreditNoteSnapshot() : array {
		return $this->credit_note_snapshot;
	}

	/**
	 * render function
	 *
	 * @return self
	 */
	public function render() : self {

		if(!$this->items){
			throw new CreditNoteException("items are not set");
		}

		$this->invoice = $this->fetchInvoice();

		$this->credit_note_snapshot['credit_note_details']['invoice_id'] = $this->invoice->id;
		$this->credit_note_snapshot['credit_note_details']['company_id'] = $this->company_id;
		$this->credit_note_snapshot['credit_note_details']['currency_id'] = $this->invoice->currency_id;
		
		$this->snapshot()->fetchTemplateContents()->modifyThemeColors()->modifyFontSize()->renderLogo()->renderClientDetails()->renderCompanyDetails()->rendeCreditNoteDetails()->renderItemRows()->renderTotals();

		return $this;

	}

}