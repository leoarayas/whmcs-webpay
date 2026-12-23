<?php

/**
 * Clevers Webpay: recovers lost payments on each cron run and adds a manual
 * "Consultar en Transbank" button to the admin invoice page.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function webpaydirecto_reconcile(?int $invoiceId = null): array
{
    require_once ROOTDIR . '/includes/gatewayfunctions.php';
    require_once ROOTDIR . '/includes/invoicefunctions.php';
    require_once ROOTDIR . '/modules/gateways/webpaydirecto/lib/Reconciler.class.php';

    return \WebpayDirecto\Reconciler::run(null, $invoiceId);
}

add_hook('AfterCronJob', 1, function () {
    try {
        webpaydirecto_reconcile();
    } catch (\Throwable $e) {
        logActivity('webpaydirecto reconcile error: ' . $e->getMessage());
    }
});

add_hook('AdminInvoicesControlsOutput', 1, function ($vars) {
    if (($vars['paymentmethod'] ?? '') !== 'webpaydirecto') {
        return '';
    }

    $invoiceId = (int) $vars['invoiceid'];
    $message = '';

    if (($_POST['webpaydirecto_check'] ?? '') === '1') {
        check_token('WHMCS.admin.default');
        $labels = [
            'recorded' => 'pago autorizado y registrado (recarga la factura)',
            'already_recorded' => 'el pago ya estaba registrado',
            'pending' => 'sin confirmar en Transbank',
            'rejected' => 'rechazado o anulado',
            'needs_review' => 'autorizado en Transbank, pero no se registró: revisar a mano',
            'error' => 'no se pudo consultar (ver el log de la pasarela)',
        ];
        $lines = [];
        foreach (webpaydirecto_reconcile($invoiceId) as $result) {
            $lines[] = $labels[$result['outcome']] ?? $result['outcome'];
        }
        $text = $lines ? implode('; ', $lines) : 'no hay pagos pendientes de los últimos 7 días';
        $message = '<p>Transbank: ' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    return '<form method="post" action="invoices.php?action=edit&amp;id=' . $invoiceId . '">'
        . generate_token()
        . '<input type="hidden" name="webpaydirecto_check" value="1">'
        . '<button type="submit" class="btn btn-default">Consultar en Transbank</button>'
        . '</form>' . $message;
});
