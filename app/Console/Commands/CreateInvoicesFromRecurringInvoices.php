<?php

namespace App\Console\Commands;

use App\Enums\RecurringInvoices\RecurringInvoiceStatus;
use App\Models\RecurringInvoice as ModelsRecurringInvoice;
use App\Modules\Payment\Enums\PaymentGateway;
use App\Modules\RecurringInvoice\RecurringInvoice;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

#[Signature('deskmint:generate-recurring-invoices')]
#[Description('Creates invoices from recurring invoices')]
class CreateInvoicesFromRecurringInvoices extends Command
{


    /**
     * Execute the console command.
     */
    public function handle()
    {

		if(Redis::exists(INVOICE_CHAIN_RUNNING)){
			logger('another invoice chain is already running');
			return ;
		}

		if(Redis::exists(config('global.invoice_lock_key'))){
			logger('invoices are locked');
			return ;
		}
		
		$gen_number = (int) config('global.recurring_invoice_batch_number');

		$company_id = ModelsRecurringInvoice::where([
            ['payment_gateway', '=', PaymentGateway::NONE->value],
            ['next_invoice_on', '<', now()],
            ['status', '=', RecurringInvoiceStatus::ACTIVE->value],
        ])->orderBy('next_invoice_on', 'asc')->value('company_id');

		if(!$company_id){
        	return;
		}

		$ids = ModelsRecurringInvoice::where([
            ['company_id', '=', $company_id],
            ['payment_gateway', '=', PaymentGateway::NONE->value],
            ['next_invoice_on', '<', now()],
            ['status', '=', RecurringInvoiceStatus::ACTIVE->value],
        ])->orderBy('next_invoice_on', 'asc')->limit($gen_number)->pluck('id')->all();

		if(!empty($ids)){
			
			$recurring_invoice = app(RecurringInvoice::class);
			$recurring_invoice->setCompanyId((int) $company_id)->setRecurringInvoiceIds((array) $ids)->executeActions(false, true);
			
		}

    }
}
