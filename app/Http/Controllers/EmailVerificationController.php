<?php

namespace App\Http\Controllers;

use App\Http\Requests\VerifyEmailCodeRequest;
use App\Mail\EmailVerificationCodeMail;
use App\Models\EmailVerificationCode;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class EmailVerificationController extends Controller
{
    /**
     * Generate a 6-digit OTP and email it to the authenticated user.
     */
    public function send(Request $request): JsonResponse
    {
        $caller = $request->user();

        if (! $caller instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($caller): JsonResponse {
            $user = User::query()->lockForUpdate()->find($caller->id);

            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            if ($user->email_verified_at !== null) {
                return response()->json([
                    'message' => 'Email is already verified.',
                ], 409);
            }

            // Invalidate any previous unused codes so only the newest code remains valid.
            EmailVerificationCode::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            EmailVerificationCode::create([
                'user_id' => $user->id,
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes(EmailVerificationCode::EXPIRES_MINUTES),
                'attempts' => 0,
                'created_at' => now(),
            ]);

            Mail::to($user->email)->send(new EmailVerificationCodeMail(
                $user,
                $code,
                EmailVerificationCode::EXPIRES_MINUTES,
            ));

            return response()->json([
                'data' => [
                    'email' => $user->email,
                    'expires_in_minutes' => EmailVerificationCode::EXPIRES_MINUTES,
                ],
                'message' => 'Verification code sent to your email.',
            ], 200);
        });
    }

    /**
     * Validate the 6-digit OTP and mark the user's email address as verified.
     */
    public function verify(VerifyEmailCodeRequest $request): JsonResponse
    {
        $caller = $request->user();

        if (! $caller instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $submittedCode = (string) $request->validated('code');

        return DB::transaction(function () use ($caller, $submittedCode): JsonResponse {
            $user = User::query()->lockForUpdate()->find($caller->id);

            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            if ($user->email_verified_at !== null) {
                return response()->json([
                    'message' => 'Email is already verified.',
                ], 409);
            }

            $record = EmailVerificationCode::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $record || $record->expires_at->isPast() || $record->attempts >= EmailVerificationCode::MAX_ATTEMPTS) {
                if ($record && $record->used_at === null) {
                    $record->forceFill(['used_at' => now()])->save();
                }

                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'code' => ['Verification code is invalid or has expired. Please request a new one.'],
                    ],
                ], 422);
            }

            if (! Hash::check($submittedCode, $record->code_hash)) {
                $attempts = $record->attempts + 1;
                $exhausted = $attempts >= EmailVerificationCode::MAX_ATTEMPTS;

                $record->forceFill([
                    'attempts' => $attempts,
                    'used_at' => $exhausted ? now() : null,
                ])->save();

                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'code' => [
                            $exhausted
                                ? 'Too many invalid attempts. Please request a new verification code.'
                                : 'Invalid verification code.',
                        ],
                    ],
                ], 422);
            }

            $verifiedAt = now();

            $record->forceFill(['used_at' => $verifiedAt])->save();
            $user->forceFill(['email_verified_at' => $verifiedAt])->save();

            ActivityLogger::log(
                $user,
                'email_verified',
                'auth',
                "Verified email address for user #{$user->id}.",
            );

            return response()->json([
                'data' => [
                    'email_verified_at' => $user->email_verified_at?->setTimezone('Asia/Manila')->toIso8601String(),
                ],
                'message' => 'Email verified successfully.',
            ], 200);
        });
    }
}
