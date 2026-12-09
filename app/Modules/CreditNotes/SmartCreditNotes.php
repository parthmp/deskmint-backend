<?php

namespace App\Modules\CreditNotes;

use App\Modules\CreditNotes\Actions\CreditNoteSnapshotGenerator;
use App\Modules\CreditNotes\Actions\Generator;
use App\Modules\CreditNotes\Actions\ItemsTransformer;
use App\Modules\CreditNotes\Actions\PoolCreator;
use App\Modules\CreditNotes\Actions\ProRataCreator;
use App\Modules\CreditNotes\Actions\Renderer;
use Illuminate\Support\Facades\Storage;

class SmartCreditNotes {

	private ?array $refund_log_ids = null;
	private int $company_id;

	public function __construct(
		private PoolCreator $pool_creator,
		private ProRataCreator $pro_rata_creator,
		private ItemsTransformer $items_transformer,
		private Renderer $renderer,
		private CreditNoteSnapshotGenerator $credit_note_snapshot_generator,
		private Generator $generator
	){}

	/**
	 * setRefundLogIds function
	 *
	 * @param array $ids
	 * @return self
	 */
	public function setRefundLogIds(array $ids) : self {
		$this->refund_log_ids = $ids;
		return $this;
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

	public function generate() : mixed {

		$pool = $this->pool_creator->setCompanyId($this->company_id)->setRefundLogIds($this->refund_log_ids)->create()->get();

		// logger('pool');
		// logger($pool);

		$items = $this->pro_rata_creator->setPool($pool)->create()->getCalculatedItems();

		logger('items');
		logger($items);

		$transformed_items = $this->items_transformer->setItems($items)->transform(true)->getTransformed();

		// logger('transformed_items');
		// logger($transformed_items);

		
		$credit_note_snapshot = $this->credit_note_snapshot_generator->setInvoiceId((int) $pool['invoice_id'])->setCompanyId((int) $pool['company_id'])->setItems($transformed_items)->generate()->get();
		logger('credit_note_snapshot');
		logger($credit_note_snapshot);

		$html = $this->renderer->setCreditNoteSnapshot($credit_note_snapshot)->render()->getHtml();

		// logger('html');
		// logger($html);

		
		$files = $this->generator->setHtml($html)->setData(['date' => $credit_note_snapshot['credit_note_details']['date'], 'timezone' => $credit_note_snapshot['meta']['timezone']])->generatePDF()->getFilenames();

		return response()->file(Storage::disk(CREDIT_NOTES_DISK)->path($files['pdf']));
		
		// logger('files');
		// logger($files);

		return $this;

	}

}