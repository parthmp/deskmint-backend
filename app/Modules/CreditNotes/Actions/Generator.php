<?php

namespace App\Modules\CreditNotes\Actions;

use App\Helpers\General;
use App\Modules\CreditNotes\Exceptions\CreditNoteException;
use Exception;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Generator {

	private ?string $html = null;
	private array $data;
	private array $filenames = [
		'pdf'	=>	'',
		'xml'	=>	''
	];

	/**
	 * setHtml function
	 *
	 * @param string $html
	 * @return self
	 */
	public function setHtml(string $html) : self {
		$this->html = $html;
		return $this;
	}

	/**
	 * setData function
	 *
	 * @param array $data
	 * @return self
	 */
	public function setData(array $data) : self {
		$this->data = $data;
		return $this;
	}

	/**
	 * getFilenames function
	 *
	 * @return array
	 */
	public function getFilenames() : array {
		return $this->filenames;
	}

	/**
	 * generateFileName function
	 *
	 * @return string
	 */
	private function generateFileName() : string {
		$filename = General::formatTimezoneDatetime($this->data['date'], (string) $this->data['timezone'], true, true);
		return (string) str_ireplace([' ', ':', '-'], '_', $filename);
	}

	/**
	 * generatePDF function
	 *
	 * @return self
	 */
	public function generatePDF() : self {

		if(!$this->html){
			throw new CreditNoteException("html is null or empty");
		}

		$pdf = App::make('dompdf.wrapper');
		$pdf->loadHTML($this->html);

		$filename = $this->generateFileName();

		$uuid = Str::uuid()->toString();

		$path = $uuid.DIRECTORY_SEPARATOR.$filename.'.pdf';

		$this->filenames['pdf'] = $path;

		$disk = Storage::disk(CREDIT_NOTES_DISK);
		
		try{

			$result = $disk->put($path, $pdf->output());

			if(!$result){
				throw new CreditNoteException('PDF save failed for credit note');
			}
			
		}catch(Exception $e){
			Log::error('PDF save failed for credit note ' . $e->getMessage());
			throw new CreditNoteException('PDF save failed for credit note');
		}

		return $this;
	
	}

}