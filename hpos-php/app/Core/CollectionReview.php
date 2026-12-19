<?php
declare(strict_types=1);
namespace App\Core;

final class CollectionReview
{
    public static function suggest(array $rows, array $parsed, string $order, ?array $old, ?array $doc): array
    {
        if ($doc && !$old) {
            $orders = array_column($rows,null,'id');
            $matches = [];
            foreach ($orders as $id=>$o) {
                if ((!empty($parsed['order']) && !strcasecmp($parsed['order'],$o['order_number'])) ||
                    (!empty($parsed['po']) && !strcasecmp($parsed['po'],(string)$o['po_number'])) ||
                    (!empty($parsed['note']) && in_array($parsed['note'],explode(',',(string)$o['notes']),true))) {
                    $matches[$id] = true;
                }
            }
            $invoices = array_values(array_filter($rows, static fn($r) => $r['invoice_no'] &&
                !strcasecmp($r['invoice_no'],$parsed['invoice_no'] ?? '') &&
                (empty($parsed['invoice_date']) || $parsed['invoice_date']===$r['invoice_date'])));
            foreach ($invoices as $i) {
                $matches[$i['id']] = true;
            }
            $order = count($rows)<=50 && count($matches)===1 ? array_key_first($matches) : '';
            $buyer = $orders[$order]['gstin'] ?? '';
            if ($buyer && !empty($parsed['gstins']) && !in_array($buyer,$parsed['gstins'],true)) {
                $order = '';
                $parsed['warnings'][] = 'Customer GSTIN differs. Check the buyer before selecting an order.';
            }
            if ($order && count($invoices)===1) {
                $old = $invoices[0];
            } elseif (!$order || $invoices) {
                $parsed['warnings'][] = 'No unique match. Verify the invoice and choose the correct dispatched order.';
            }
        }
        $values = array_filter($parsed,static fn($v)=>$v!=='') + ($old ?? []);
        if ($doc) {
            $values['reason'] = 'Verified against '.$doc['filename'];
        }
        $values['order_id'] = $old['id'] ?? $order;
        $values['previous'] = $old['entry_id'] ?? '';
        if (!empty($parsed['disputed']) || ($old && isset($parsed['receipt']) && !isset($parsed['received']))) {
            $values['received'] = '';
        }
        if ($doc && !empty($parsed['total']) && $old && (float)$parsed['total'] !== (float)$old['total']) {
            $parsed['warnings'][] = 'The invoice amount has changed. Check the previous amount below.';
        }
        return [$values,$parsed,$old];
    }
}
