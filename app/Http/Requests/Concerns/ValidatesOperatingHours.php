<?php

namespace App\Http\Requests\Concerns;

use App\Services\SettingsService;

trait ValidatesOperatingHours
{
    /** @return array<string, list<mixed>> */
    protected function operatingHoursRules(string $field, bool $required = false): array
    {
        $rules = [$field => [$required ? 'required' : 'nullable', 'array']];

        foreach (SettingsService::DAYS as $day) {
            $rules["{$field}.{$day}"] = ["required_with:{$field}", 'array'];
            $rules["{$field}.{$day}.open"] = ["required_with:{$field}", 'boolean'];
            $rules["{$field}.{$day}.from"] = ["required_if:{$field}.{$day}.open,true", 'nullable', 'date_format:H:i'];
            $rules["{$field}.{$day}.to"] = ["required_if:{$field}.{$day}.open,true", 'nullable', 'date_format:H:i', "after:{$field}.{$day}.from"];
        }

        return $rules;
    }
}
