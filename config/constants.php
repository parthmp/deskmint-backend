<?php

	
	if(!defined('ISC_INVOICE_GENERAL_DETAILS_TYPE')) define('ISC_INVOICE_GENERAL_DETAILS_TYPE', 'invoice_general');
	
	if(!defined('ISC_INVOICE_NUMBERS_TYPE')) define('ISC_INVOICE_NUMBERS_TYPE', 'invoice_numbers');
	
	if(!defined('ISC_INVOICE_COMPANY_DETAILS_TYPE')) define('ISC_INVOICE_COMPANY_DETAILS_TYPE', 'invoice_company_details');
	
	if(!defined('ISC_INVOICE_COMPANY_ADDRESS_TYPE')) define('ISC_INVOICE_COMPANY_ADDRESS_TYPE', 'invoice_company_address');

	if(!defined('ISC_PRODUCT_COLUMNS_TYPE')) define('ISC_PRODUCT_COLUMNS_TYPE', 'invoice_product_columns');
	
	if(!defined('ISC_INVOICE_DETAILS_TYPE')) define('ISC_INVOICE_DETAILS_TYPE', 'invoice_invoice_details');

	if(!defined('ISC_RECURRING_INVOICE_DETAILS_TYPE')) define('ISC_RECURRING_INVOICE_DETAILS_TYPE', 'recurring_invoice_invoice_details');
	
	if(!defined('ISC_INVOICE_CLIENT_DETAILS_TYPE')) define('ISC_INVOICE_CLIENT_DETAILS_TYPE', 'invoice_client_details');

	if(!defined('ISC_INVOICE_TOTAL_FIELDS_TYPE')) define('ISC_INVOICE_TOTAL_FIELDS_TYPE', 'invoice_total_fields');

	if(!defined('ISC_INVOICE_NUMBER_RESET_TYPE')) define('ISC_INVOICE_NUMBER_RESET_TYPE', 'invoice_number_reset');

	if(!defined('ESC_EMAIL_CONTENT_TYPE')) define('ESC_EMAIL_CONTENT_TYPE', 'email_content');

	if(!defined('ESC_EMAIL_REMINDERS_TYPE')) define('ESC_EMAIL_REMINDERS_TYPE', 'email_reminders');

	if(!defined('ESC_EMAIL_SMTP_TYPE')) define('ESC_EMAIL_SMTP_TYPE', 'email_smtp');

	if(!defined('ESC_EMAIL_REFUNDS')) define('ESC_EMAIL_REFUNDS', 'email_refunds');

	if(!defined('PAYMENTS_PAYPAL_TYPE')) define('PAYMENTS_PAYPAL_TYPE', 'payments_paypal');

	if(!defined('PAYMENTS_STRIPE_TYPE')) define('PAYMENTS_STRIPE_TYPE', 'payments_stripe');

	if(!defined('DISCOUNT_TYPE_PERCENTAGE')) define('DISCOUNT_TYPE_PERCENTAGE', 1);
	
	if(!defined('DISCOUNT_TYPE_AMOUNT')) define('DISCOUNT_TYPE_AMOUNT', 2); /* avoiding 0 and 1 and using 1 and 2 to avoid boolean confusion. */

	/**
	 * use these constants to compare values in db for payment gateway/methods.
	 * start
	 */
	if(!defined('PAYMENT_CASH')) define('PAYMENT_CASH', 1);
	if(!defined('PAYMENT_NETBANKING')) define('PAYMENT_NETBANKING', 2);
	if(!defined('PAYMENT_PAYPAL')) define('PAYMENT_PAYPAL', 3);
	if(!defined('PAYMENT_STRIPE')) define('PAYMENT_STRIPE', 4);
	/**
	 * end
	 */

	//if(!defined('PAYMENT_NOTIFICATION_URL')) define('PAYMENT_NOTIFICATION_URL', '/api/record-payment');
	if(!defined('PAYMENT_CANCEL_URL')) define('PAYMENT_CANCEL_URL', '/payments/payment-cancel');
	if(!defined('PAYMENT_SUCCESS_URL')) define('PAYMENT_SUCCESS_URL', '/payments/payment-success');


	if(!defined('INVOICES_DISK')) define('INVOICES_DISK', 'invoices_storage');
	if(!defined('CREDIT_NOTES_DISK')) define('CREDIT_NOTES_DISK', 'credit_notes_storage');

	if(!defined('INVOICE_CHAIN_RUNNING')) define('INVOICE_CHAIN_RUNNING', 'invoice_chain_running');
