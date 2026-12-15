<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Customer;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class CustomerService
{
    public function __construct(private readonly DocumentNumberService $numbers) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): Customer
    {
        return DB::transaction(function () use ($data, $actor): Customer {
            $customer = new Customer($this->attributes($data));
            $customer->customer_code = $this->numbers->next(DocumentType::Customer, null);
            $customer->created_by = $actor->id;
            $customer->save();

            return $customer;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Customer $customer, array $data): Customer
    {
        $customer->update($this->attributes($data));

        return $customer;
    }

    /**
     * Customers in the same organization with the same normalized phone number.
     *
     * @return Collection<int, Customer>
     */
    public function duplicatesOf(string $phone, ?int $ignoreId = null): Collection
    {
        $normalized = PhoneNumber::normalize($phone);

        if ($normalized === '') {
            return new Collection;
        }

        return Customer::query()
            ->where('phone_normalized', $normalized)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->orderBy('full_name')
            ->limit(5)
            ->get(['id', 'customer_code', 'full_name', 'phone']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        return [
            'full_name' => trim((string) $data['full_name']),
            'phone' => trim((string) $data['phone']),
            'phone_normalized' => PhoneNumber::normalize((string) $data['phone']),
            'email' => $data['email'] ?? null,
            'address' => $data['address'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }
}
