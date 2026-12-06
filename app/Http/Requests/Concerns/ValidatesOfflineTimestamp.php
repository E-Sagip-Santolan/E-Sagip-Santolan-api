<?php

namespace App\Http\Requests\Concerns;

use Carbon\Carbon;
use Illuminate\Validation\Validator;

/**
 * Shared validation rules and clock-skew guards for offline attendance timestamps.
 */
trait ValidatesOfflineTimestamp
{
    /**
     * Validate that offline timestamps are present when recorded_offline is true,
     * omitted when online, and within an acceptable device clock-skew window.
     */
    protected function validateOfflineTimestamp(Validator $validator, string $timestampField): void
    {
        $validator->after(function (Validator $validator) use ($timestampField): void {
            if ($validator->errors()->has('recorded_offline') || $validator->errors()->has($timestampField)) {
                return;
            }

            $isOffline = $this->boolean('recorded_offline');
            $rawTimestamp = $this->input($timestampField);
            $hasTimestamp = $rawTimestamp !== null && $rawTimestamp !== '';

            if ($isOffline && ! $hasTimestamp) {
                $validator->errors()->add(
                    $timestampField,
                    "The {$timestampField} timestamp is required when recorded_offline is true.",
                );

                return;
            }

            if (! $isOffline && $hasTimestamp) {
                $validator->errors()->add(
                    $timestampField,
                    "The {$timestampField} field may only be sent when recorded_offline is true.",
                );

                return;
            }

            if (! $isOffline) {
                return;
            }

            $timestamp = Carbon::parse((string) $rawTimestamp)->utc();
            $now = now()->utc();

            // Allow up to 5 minutes of device clock drift while blocking far-future timestamps.
            if ($timestamp->greaterThan($now->copy()->addMinutes(5))) {
                $validator->errors()->add(
                    $timestampField,
                    "The {$timestampField} timestamp cannot be more than 5 minutes in the future.",
                );

                return;
            }

            if ($timestamp->lessThan($now->copy()->subDays(30))) {
                $validator->errors()->add(
                    $timestampField,
                    "The {$timestampField} timestamp cannot be older than 30 days.",
                );
            }
        });
    }
}
