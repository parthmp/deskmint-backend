<?php

namespace App\Services\EmailSettingsRefunds;

use App\Helpers\Sanitize;
use App\Modules\Settings\Settings;

/**
 * EmailSettingsRefundService class
 */
class EmailSettingsRefundService{

	public function __construct(
		private Settings $settings
	){}

	/**
	 * fetch function
	 *
	 * @param integer $company_id
	 * @return array
	 */
	public function fetch(int $company_id) : array {
		return $this->settings->setCompanyId((int) $company_id)->fetch()->EmailSettingsRefunds();
	}

	/**
	 * upsert function
	 *
	 * @param integer $company_id
	 * @param array $data
	 * @return boolean
	 */
	public function upsert(int $company_id, array $data) : bool {
		
		$email_content_invoice_refund = $data['email_content_invoice_refund'] ?? '';
		$email_content_payment_refund = $data['email_content_payment_refund'] ?? '';

		$email_content_invoice_refund = Sanitize::input($email_content_invoice_refund);
		$email_content_payment_refund = Sanitize::input($email_content_payment_refund);

		return $this->settings->setCompanyId((int) $company_id)->upsert(ESC_EMAIL_REFUNDS, [
			'email_content_invoice_refund'	=>	$email_content_invoice_refund,
			'email_content_payment_refund'	=>	$email_content_payment_refund,
		]);

	}

}