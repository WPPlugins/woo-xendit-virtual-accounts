<?php

if (!defined('ABSPATH')) {
    exit;
}

final class WC_Xendit_PG_Helper
{
    /**
     * @param WC_Order $order
     * @param $notes
     * @param $success_payment_status
     * @param $transaction_id
     * @return void
     */
    public static function complete_payment(WC_Order $order, $notes, $success_payment_status = 'processing', $transaction_id = '')
    {
        // Add a default payment status.
        // Our default value doesn't working properly on some merchant's site.
        if (empty($success_payment_status)) {
            $success_payment_status = "processing";
        }

        $order->add_order_note('<b>Xendit payment successful.</b><br>' . $notes);
        $order->payment_complete($transaction_id);

        if ($success_payment_status != 'default' && $order->get_status() != $success_payment_status) {
            $order->set_status($success_payment_status, '--');
            $order->save();
        }

        // Reduce stock levels
        wc_reduce_stock_levels($order->get_id());
    }

    public static function cancel_order($order, $note)
    {
        $order->update_status('wc-cancelled');
        $order->add_order_note($note);
    }
}
