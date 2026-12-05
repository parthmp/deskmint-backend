<?php

namespace App\Modules\CreditNotes\Jobs;

use App\Modules\CreditNotes\Actions\NormalizeItems;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class NormalizeItemsJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(
		private int $company_id,
		private array $invoice_ids
	){}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $normalize_items = app(NormalizeItems::class);
		$normalize_items->setCompanyId($this->company_id)->setInvoiceIds($this->invoice_ids)->normalize()->insert();
    }
}
