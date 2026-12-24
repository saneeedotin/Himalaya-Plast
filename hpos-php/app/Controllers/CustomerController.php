<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;

final class CustomerController extends Controller
{
    public function index(): void
    {
        $this->render('customers/index', ['title' => 'Customers', 'customers' => Db::rows('sp_customer_list', [$this->uid()])]);
    }

    public function create(): void
    {
        $this->render('customers/form', ['title' => 'New customer', 'customer' => null, 'row' => []]);
    }

    public function store(): void
    {
        $row = $this->formRow();
        $this->saving(function () use ($row) {
            $id = $this->save(null, $row);
            Flash::success('Customer created.');
            redirect('/customers/' . $id);
        }, 'customers/form', ['title' => 'New customer', 'customer' => null, 'row' => $row]);
    }

    public function show(array $p): void
    {
        $sets = Db::call('sp_customer_get', [$this->uid(), $p['id']]);
        $customer = $this->must($sets[0][0] ?? null);
        $this->render('customers/show', [
            'title'     => $customer['name'],
            'customer'  => $customer,
            'orders'    => $sets[2] ?? [],
            'ledger'    => $sets[3][0] ?? null,
            'insight'   => $sets[4][0] ?? null,
        ]);
    }

    public function edit(array $p): void
    {
        $customer = $this->load($p['id']);
        $this->render('customers/form', ['title' => 'Edit customer', 'customer' => $customer, 'row' => $customer]);
    }

    public function update(array $p): void
    {
        $customer = $this->load($p['id']);
        $row = $this->formRow();
        $this->saving(function () use ($customer, $row) {
            $this->save($customer['id'], $row);
            Flash::success('Customer saved.');
            redirect('/customers/' . $customer['id']);
        }, 'customers/form', ['title' => 'Edit customer', 'customer' => $customer, 'row' => $row]);
    }

    public function destroy(array $p): void
    {
        Db::call('sp_customer_delete', [$this->uid(), $p['id']]);
        Flash::success('Customer deleted.');
        redirect('/customers');
    }

    private function load(string $id): array
    {
        return $this->must(Db::row('sp_customer_get', [$this->uid(), $id]));
    }

    private function formRow(): array
    {
        return [
            'name'  => $this->str('name'),
            'gstin' => strtoupper($this->str('gstin')),
            'email' => $this->str('email'),
            'phone' => $this->str('phone'),
            'credit_days' => $this->str('credit_days'),
            'credit_limit' => $this->str('credit_limit'),
            'billing_address' => $this->str('billing_address'),
            'place_state' => $this->str('place_state'),
        ];
    }

    private function save(?string $id, array $row): string
    {
        if ($row['name'] === '') {
            throw new AppError('The customer name is required.');
        }
        if ($row['gstin'] !== '' && !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][A-Z\d]Z[A-Z\d]$/', $row['gstin'])) {
            throw new AppError('That GSTIN is not in the 15-character GST format.');
        }
        if ($row['email'] !== '' && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            throw new AppError('That email address does not look right.');
        }
        if (!in_array($row['credit_days'], ['', '0', '30', '45', '80'], true)
            || ($row['credit_limit'] !== '' && !preg_match('/^\d{1,14}(?:\.\d{1,2})?$/D', $row['credit_limit']))) {
            throw new AppError('Choose the terms and enter a nonnegative credit limit in rupees.');
        }
        if (mb_strlen($row['billing_address']) > 255 || ($row['place_state'] !== '' && !preg_match('/^\d{2}$/D',$row['place_state']))) {
            throw new AppError('Check the billing address and two-digit place of supply code.');
        }
        return (string) Db::callOut('sp_customer_save_terms', [
            $this->uid(), $id, $row['name'], $row['gstin'] ?: null, $row['email'] ?: null, $row['phone'] ?: null,
            $row['credit_days'] === '' ? null : $row['credit_days'],
            $row['credit_limit'] === '' ? null : $row['credit_limit'],
            $row['billing_address'] ?: null, $row['place_state'] ?: null,
        ])[0];
    }
}
