<?php

namespace App\Notifications;

use App\Console\Commands\PruneReportExports;
use Illuminate\Notifications\Notification;

/** Tells a user their large export is ready. The file stays on the server and is downloaded through the notification. */
class ReportReadyNotification extends Notification
{
    public const KIND = 'report.ready';

    public function __construct(
        public readonly string $title,
        public readonly string $path,
        public readonly string $fileName,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'title' => __(':report is ready to download', ['report' => $this->title]),
            'body' => __('The file is kept for :days days.', ['days' => PruneReportExports::KEEP_DAYS]),
            'export_path' => $this->path,
            'file_name' => $this->fileName,
        ];
    }
}
