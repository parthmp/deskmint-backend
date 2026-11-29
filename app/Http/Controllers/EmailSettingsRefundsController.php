<?php

namespace App\Http\Controllers;

use App\Helpers\General;
use App\Helpers\Sanitize;
use App\Http\Requests\GenericRequest;
use App\Services\EmailSettingsRefunds\EmailSettingsRefundService;
use Exception;
use Illuminate\Http\Request;

class EmailSettingsRefundsController extends Controller{

    public function __construct(
		private EmailSettingsRefundService $email_settings_refund_service
	){}

	public function show(GenericRequest $request){

		$data = $request->validated();
		$company_id = $data['company_id'];

		try{
			return $this->email_settings_refund_service->fetch($company_id);
		}catch(Exception $e){
			return General::wentWrong($e);
		}

	}
	
	public function upsert(Request $request){

		$company_id = Sanitize::input($request->input('company_id'));

		try{
			logger('outside');
			if($this->email_settings_refund_service->upsert((int) $company_id, $request->all())){
				return response(['message' => 'Saved successfully', 'validity' => 'saved_success'], 200);
			}

			return General::wentWrong();

		}catch(Exception $e){
			return General::wentWrong($e);
		}

	}

}
