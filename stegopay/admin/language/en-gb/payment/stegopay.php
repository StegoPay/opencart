<?php
// Heading
$_['heading_title']        = 'Crypto payments (StegoPay)';

// Text
$_['text_extension']       = 'Extensions';
$_['text_success']         = 'Success: crypto payment settings saved.';
$_['text_edit']            = 'Edit crypto payments';
$_['text_webhook']         = 'Webhook URL: set it in the StegoPay dashboard (live and test can share it) and paste each signing secret below.';
$_['text_saved']           = 'Saved. Leave empty to keep it.';
$_['text_notes']           = 'Prices are charged in US dollars: other currencies are converted with the European Central Bank\'s daily rate (frankfurter.dev), cached for an hour. Unpaid crypto orders stay under Missing Orders until paid. Refunds are not automatic: send them from your own wallet.';

// Entry
$_['entry_title']          = 'Title';
$_['entry_description']    = 'Description';
$_['entry_live_api_key']   = 'Live API key';
$_['entry_live_secret']    = 'Live webhook secret';
$_['entry_test_mode']      = 'Test mode';
$_['entry_test_api_key']   = 'Test API key';
$_['entry_test_secret']    = 'Test webhook secret';
$_['entry_accept_late']    = 'Late payments';
$_['entry_powered_by']     = 'Powered by';
$_['entry_paid_status']    = 'Paid order status';
$_['entry_review_status']  = 'Check-needed order status';
$_['entry_geo_zone']       = 'Geo Zone';
$_['entry_status']         = 'Status';
$_['entry_sort_order']     = 'Sort Order';

// Help
$_['help_title']           = 'What customers see at checkout.';
$_['help_test_mode']       = 'Use the test keys (no real coins).';
$_['help_accept_late']     = 'Mark orders paid when paid in full after the 30-minute price window. Off: they go to the check-needed status.';
$_['help_powered_by']      = 'Show a small "Powered by StegoPay" line under the payment option at checkout.';
$_['help_review_status']   = 'Short payments, changed totals and late payments (when off) wait here for you.';

// Error
$_['error_permission']     = 'Warning: You do not have permission to modify crypto payments!';
$_['error_paid_status']    = 'Choose the status for paid orders.';
