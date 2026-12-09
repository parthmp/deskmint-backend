<?php

namespace App\Modules\CreditNotes\Actions;

use App\Modules\CreditNotes\DB\DB;
use App\Modules\CreditNotes\Exceptions\CreditNoteException;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class Renderer {

	private ?array $snapshot;
	private string $html = '';

	/**
	 * setCreditNoteSnapshot function
	 *
	 * @param array $snapshot
	 * @return self
	 */
	public function setCreditNoteSnapshot(array $snapshot) : self {
		$this->snapshot = $snapshot;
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
	 * fetchTemplateContents function
	 *
	 * @return self
	 */
	private function fetchTemplateContents() : self {
		
		$template = $this->snapshot['meta']['template'] ?? null;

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
			$logo = '<img width="'.$this->snapshot['meta']['logo_size'].'" src="data:'.$mime.';base64, '.$encoded.'">';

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

		$primary = $this->snapshot['settings']['theme']['primary'];	

		$secondary = $this->snapshot['settings']['theme']['secondary'];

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

		$this->html = str_ireplace('{{$render_font_size}}', $this->snapshot['settings']['fonts']['font_size'], $this->html);
		$this->html = str_ireplace('{{$render_font_size_inc}}', $this->snapshot['settings']['fonts']['font_size_inc'], $this->html);

		return $this;
	}

	/**
	 * renderClientDetails function
	 *
	 * @return self
	 */
	private function renderClientDetails() : self {

		$client_details_html = '';

		foreach($this->snapshot['client'] as $field){

			$client_details_html .= '<p class="'.strtolower(str_ireplace('#', 'number', str_ireplace(' ', '_', $field['text']))).'">';

			if(strtolower($field['text']) === 'phone' || strtolower($field['text']) === 'gst/tax #' || strtolower($field['text']) === 'website'){
				$client_details_html .= $field['text'].' : '.$field['value'];
			}else{
				$client_details_html .= ' '.$field['value'];
			}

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

		foreach($this->snapshot['company'] as $field){

			$company_details_html .= '<p class="'.strtolower(str_ireplace('#', 'number', str_ireplace(' ', '_', $field['text']))).'">';

			if(strtolower($field['text']) === 'phone'){
				$company_details_html .= $field['text'].' : '.$field['value'];
			}else{
				if(str_contains(strtolower($field['text']), strtolower('gst')) || str_contains(strtolower($field['text']), strtolower('vat'))){
					$company_details_html .= 'GST/VAT: '.$field['value'];
				}else{
					$company_details_html .= ' '.$field['value'];
				}
				
			}

			$company_details_html .= '</p>';

		}

		$this->html = str_ireplace('{{$render_company_details}}', $company_details_html, $this->html);

		return $this;

	}

	/**
	 * rendeCreditNoteDetails function
	 *
	 * @return self
	 */
	private function rendeCreditNoteDetails() : self {

		$credit_note_details = '';

		$credit_note_number = $this->snapshot['meta']['credit_note_number'];

		$issue_date = Carbon::parse($this->snapshot['credit_note_details']['date'], $this->snapshot['meta']['timezone']);

		$credit_note_details .= '<p class="invoice_number">Credit note #: '.$credit_note_number.'</p>';
		$credit_note_details .= '<p class="invoice_number">Ref invoice #: '.$this->snapshot['credit_note_details']['ref_invoice_number'].'</p>';
		$credit_note_details .= '<p class="date">Date: '.$issue_date->format('d-M-Y').'</p>';
		$credit_note_details .= '<p class="date">Total: '.$this->snapshot['items']['totals']['total'].' '.$this->snapshot['credit_note_details']['currency_code'].'</p>';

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

		foreach($this->snapshot['items']['headers'] as $header){
			$html .= '<th>'.$header.'</th>';
		}

		$html .= '</tr>';
		
		foreach($this->snapshot['items']['rows'] as $row){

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

		$currency_code = $this->snapshot['credit_note_details']['currency_code'];

		$html = '';

		$html .= '<p class="total_fields">Subtotal: '.$this->snapshot['items']['totals']['subtotal'].' '.$currency_code.'</p>';
		$html .= '<p class="total_fields">Total Taxs: '.$this->snapshot['items']['totals']['tax_amount'].' '.$currency_code.'</p>';
		$html .= '<p class="total_fields">Total: '.$this->snapshot['items']['totals']['total'].' '.$currency_code.'</p>';

		$this->html = str_ireplace('{{$render_total_fields}}', $html, $this->html);

		$this->html = str_ireplace('{{$render_terms}}', '', $this->html);
		$this->html = str_ireplace('{{$render_footer}}', '', $this->html);
		$this->html = str_ireplace('Status : {{$invoice_status}}', '', $this->html);

		return $this;

	}

	/**
	 * render function
	 *
	 * @return self
	 */
	public function render() : self {

		if(!$this->snapshot['items']){
			throw new CreditNoteException("items are not set");
		}
	
		$this->fetchTemplateContents()->modifyThemeColors()->modifyFontSize()->renderLogo()->renderClientDetails()->renderCompanyDetails()->rendeCreditNoteDetails()->renderItemRows()->renderTotals();

		return $this;

	}

}