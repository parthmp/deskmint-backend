<?php

use App\Http\Controllers\GatewayController;
use App\Modules\CreditNotes\Actions\NormalizeItems;
use App\Modules\CreditNotes\SmartCreditNotes;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
	
	$smart_notes = app(SmartCreditNotes::class);	
	//$smart_notes->setCompanyId(1)->setRefundLogIds([249, 250, 251, 252])->generate();
	return $smart_notes->setCompanyId(1)->setRefundLogIds([281])->generate();

	return 'welcome';
});

Route::get('/activate-recurring-payment/{uuid}', [GatewayController::class, 'activateRecurringPayment'])->name('recurring_invoice.activate')->middleware('signed');
Route::post('/activate-recurring-payment/checkout/{uuid}', [GatewayController::class, 'generateUrlForRecurringInvoice'])->name('recurring_invoice.activate.checkout')->middleware('signed');
Route::get('/activate-recurring-payment/failure/{payment_method}', [GatewayController::class, 'failedToConnect']);

Route::get('/pay-request/{uuid}', [GatewayController::class, 'showPaymentPageForRequest'])->name('payment_request.pay')->middleware('signed');
Route::post('/pay-request/checkout/{uuid}', [GatewayController::class, 'generateUrlForRequest'])->name('payment_request.pay.checkout')->middleware('signed');
Route::get('/pay-request/failure/{payment_method}', [GatewayController::class, 'failedToConnect']);

Route::get('/pay-invoice/{uuid}', [GatewayController::class, 'showPaymentPage'])->name('invoice.pay')->middleware('signed');
Route::post('/pay-invoice/checkout/{uuid}', [GatewayController::class, 'generateUrl'])->name('invoice.pay.checkout')->middleware('signed');
Route::get('/pay-invoice/failure/{payment_method}', [GatewayController::class, 'failedToConnect']);