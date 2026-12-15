<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\RepairStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Device;
use App\Models\DeviceBrand;
use App\Models\DeviceModel;
use App\Models\RepairJob;
use App\Models\RepairPhoto;
use App\Models\RepairStatusHistory;
use App\Models\User;
use App\Support\ImageUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Receives a device for repair. Everything happens in one database
 * transaction: customer and device lookup or creation, the job number,
 * the job itself, its first status history row and the intake photos.
 * Files are removed again if the transaction fails.
 */
class RepairIntakeService
{
    public const MAX_PHOTOS = 10;

    public const PHOTO_DISK = 'local';

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly CustomerService $customers,
        private readonly SettingsService $settings,
        private readonly RepairNotifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated by RepairIntakeRequest
     * @param  list<UploadedFile>  $photos
     */
    public function receive(User $actor, Branch $branch, array $data, array $photos = []): RepairJob
    {
        $stored = [];

        try {
            return DB::transaction(function () use ($actor, $branch, $data, $photos, &$stored): RepairJob {
                $customer = $this->resolveCustomer($actor, $data);
                $device = $this->resolveDevice($customer, $data);
                $estimate = (string) ($data['estimated_cost'] ?? '0');

                $job = new RepairJob([
                    'branch_id' => $branch->id,
                    'tracking_number' => $this->numbers->next(DocumentType::RepairJob, $branch),
                    'customer_id' => $customer->id,
                    'device_id' => $device->id,
                    'received_by' => $actor->id,
                    'technician_id' => $data['technician_id'] ?? null,
                    'original_repair_job_id' => $data['original_repair_job_id'] ?? null,
                    'status_code' => RepairStatus::Received->value,
                    'received_at' => now(),
                    'estimated_completion_at' => $data['estimated_completion_at'] ?? null,
                    'reported_problem' => $data['reported_problem'],
                    'device_condition' => $data['device_condition'] ?? null,
                    'physical_damage' => $data['physical_damage'] ?? null,
                    'accessories_received' => $data['accessories_received'] ?? null,
                    'device_passcode' => filled($data['device_passcode'] ?? null) ? $data['device_passcode'] : null,
                    'initial_diagnosis' => $data['initial_diagnosis'] ?? null,
                    'estimated_cost' => $estimate,
                    'down_payment' => '0.00',
                    'balance' => $estimate,
                    'warranty_days' => (int) ($data['warranty_days'] ?? $this->settings->get($branch->organization_id, 'operations.default_warranty_days', 30)),
                    'priority' => $data['priority'] ?? 'normal',
                    'customer_snapshot' => $customer->only(['id', 'customer_code', 'full_name', 'phone', 'email', 'address']),
                    'branch_snapshot' => $branch->only(['id', 'code', 'name', 'address', 'phone']),
                    'business_snapshot' => $this->businessSnapshot($branch),
                ]);
                $job->forceFill(['organization_id' => $branch->organization_id])->save();

                (new RepairStatusHistory([
                    'branch_id' => $branch->id,
                    'repair_job_id' => $job->id,
                    'previous_status' => null,
                    'new_status' => RepairStatus::Received->value,
                    'changed_by' => $actor->id,
                    'remarks' => isset($data['original_repair_job_id']) ? 'Warranty claim' : 'Device received',
                ]))->forceFill(['organization_id' => $branch->organization_id])->save();

                foreach (array_slice($photos, 0, self::MAX_PHOTOS) as $file) {
                    $stored[] = $path = ImageUpload::store(
                        $file, self::PHOTO_DISK, "repairs/{$branch->organization_id}/{$job->id}", 1600, 'photos',
                    );
                    (new RepairPhoto([
                        'branch_id' => $branch->id,
                        'repair_job_id' => $job->id,
                        'path' => $path,
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'mime' => 'image/png',
                        'size' => (int) Storage::disk(self::PHOTO_DISK)->size($path),
                        'stage' => 'intake',
                        'uploaded_by' => $actor->id,
                    ]))->forceFill(['organization_id' => $branch->organization_id])->save();
                }

                DB::afterCommit(fn () => $this->notifier->received($job, $actor));

                return $job;
            });
        } catch (\Throwable $e) {
            Storage::disk(self::PHOTO_DISK)->delete($stored);

            throw $e;
        }
    }

    /**
     * Business details and receipt texts as they are today. Printouts use this copy, so later
     * changes to the business profile or receipt settings do not alter documents already issued.
     *
     * @return array<string, mixed>
     */
    private function businessSnapshot(Branch $branch): array
    {
        $organization = $branch->organization;
        $receipt = $this->settings->group($organization, 'receipt');

        return [
            ...$organization->only(['name', 'legal_name', 'address', 'phone', 'email', 'currency', 'timezone', 'logo_path']),
            'registration' => (array) $organization->registration_info,
            'receipt' => [
                'header' => $receipt['header'] ?? null,
                'footer' => $this->settings->receiptFooter($branch),
                'terms' => $receipt['terms'] ?? null,
                'show_logo' => (bool) ($receipt['show_logo'] ?? true),
                'show_registration' => (bool) ($receipt['show_registration'] ?? true),
                'paper_size' => $receipt['paper_size'] ?? '80mm',
            ],
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function resolveCustomer(User $actor, array $data): Customer
    {
        if (($data['customer_mode'] ?? 'existing') === 'new') {
            return $this->customers->create([
                'full_name' => $data['new_customer_name'],
                'phone' => $data['new_customer_phone'],
                'email' => $data['new_customer_email'] ?? null,
            ], $actor);
        }

        return Customer::query()->findOrFail((int) $data['customer_id']);
    }

    /** @param  array<string, mixed>  $data */
    private function resolveDevice(Customer $customer, array $data): Device
    {
        if (($data['device_mode'] ?? 'new') === 'existing' && ! empty($data['device_id'])) {
            return Device::query()->where('customer_id', $customer->id)->findOrFail((int) $data['device_id']);
        }

        $brandText = trim((string) $data['brand_text']);
        $modelText = trim((string) $data['model_text']);
        $brand = DeviceBrand::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($brandText)])->first();
        $model = $brand
            ? DeviceModel::query()->where('brand_id', $brand->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($modelText)])->first()
            : null;

        $device = new Device([
            'customer_id' => $customer->id,
            'brand_id' => $brand?->id,
            'model_id' => $model?->id,
            'brand_text' => $brandText,
            'model_text' => $modelText,
            'imei' => filled($data['imei'] ?? null) ? $data['imei'] : null,
            'serial_number' => filled($data['serial_number'] ?? null) ? $data['serial_number'] : null,
            'color' => $data['color'] ?? null,
        ]);
        $device->forceFill(['organization_id' => $customer->organization_id])->save();

        return $device;
    }
}
