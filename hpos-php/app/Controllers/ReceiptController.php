<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;

/** Goods-receipt notes book accepted quantities and leave unfilled lines open. */
final class ReceiptController extends Controller
{
    public function receive(): void
    {
        $order = $this->str('purchase_order_id');
        if ($order === '') {
            throw new AppError('Choose the purchase order.');
        }
        $uploads = $_FILES['photos'] ?? [];
        $errors = $uploads['error'] ?? [];
        if (!is_array($errors) || !$errors || count($errors) > 3) {
            throw new AppError('Add between one and three receipt photos.');
        }

        $photos = [];
        $fileInfo = new \finfo(FILEINFO_MIME_TYPE);
        foreach ($errors as $i => $error) {
            $path = $uploads['tmp_name'][$i];
            if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($path) || $uploads['size'][$i] > 2 * 1024 * 1024) {
                throw new AppError('Each photo must upload successfully and be 2 MB or smaller.');
            }
            $mime = $fileInfo->file($path);
            $data = file_get_contents($path);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || !$data || getimagesizefromstring($data) === false) {
                throw new AppError('Choose a JPEG, PNG or WebP photo.');
            }
            $photos[] = ['mime' => $mime, 'data' => base64_encode($data)];
        }

        $payload = $photos;
        if (isset($_POST['previous']) || isset($_POST['accepted'])) {
            $lines = [];
            foreach ((array)($_POST['accepted'] ?? []) as $line => $accepted) {
                $rejected = $_POST['rejected'][$line] ?? '0';
                foreach ([$accepted,$rejected] as $qty) {
                    if (!is_string($qty) || !preg_match('/^\d{1,13}(\.\d{1,3})?$/D',$qty)) {
                        throw new AppError('Use nonnegative receipt quantities with up to three decimal places.');
                    }
                }
                $lines[] = ['id'=>$line,'accepted'=>$accepted,'rejected'=>$rejected];
            }
            $payload = ['photos'=>$photos,'previous'=>(int)$this->str('previous'),'lines'=>$lines];
        }
        $id = Db::callOut('sp_grn_record', [$this->uid(), $order, null, json_encode($payload, JSON_THROW_ON_ERROR)])[0];
        Flash::success('Materials received. Photos and stock entries are saved on the receipt.');
        redirect('/receipts/' . $id);
    }

    public function show(array $p): void
    {
        $sets = Db::call('sp_grn_get', [$this->uid(), $p['id']]);
        $grn = $this->must($sets[0][0] ?? null);
        $this->render('receipts/show', [
            'title' => $grn['receipt_number'], 'grn' => $grn, 'lines' => $sets[1] ?? [],
            'photos' => Db::rows('sp_receipt_photo_list', [$this->uid(), $p['id']]),
            'allocations' => Db::rows('sp_receipt_allocations', [$this->uid(), $p['id']]),
        ]);
    }

    public function photo(array $p): void
    {
        $photo = $this->must(Db::row('sp_receipt_photo_get', [$this->uid(), $p['id'], $p['photo']]));
        header('Content-Type: ' . $photo['mime']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        echo $photo['photo_data'];
    }

    public function submit(array $p): void
    {
        Db::call('sp_grn_submit', [$this->uid(), $p['id']]);
        Flash::success('Receipt submitted. The stock is booked and the purchase order is closed.');
        redirect('/receipts/' . $p['id']);
    }
}
