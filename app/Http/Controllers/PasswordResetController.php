<?php

namespace App\Http\Controllers;

use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Mail\PasswordResetCodeMail;
use App\Models\PasswordResetCode;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\LoginLockout;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class PasswordResetController extends Controller
{
    public function __construct(
        private readonly LoginLockout $loginLockout,
    ) {}

    /**
     * Send a 6-digit password reset OTP for an active account while preventing email enumeration.
     */
    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->validated('email')));
        $user = User::query()->where('email', $email)->first();

        if ($user && $this->isEligibleAccount($user)) {
            DB::transaction(function () use ($user): void {
                // Invalidate any prior unused reset codes so only the newest code remains active.
                PasswordResetCode::query()
                    ->where('user_id', $user->id)
                    ->whereNull('used_at')
                    ->update(['used_at' => now()]);

                $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

                PasswordResetCode::create([
                    'user_id' => $user->id,
                    'code_hash' => Hash::make($code),
                    'expires_at' => now()->addMinutes(PasswordResetCode::EXPIRES_MINUTES),
                    'attempts' => 0,
                    'created_at' => now(),
                ]);

                Mail::to($user->email)->send(new PasswordResetCodeMail(
                    $user,
                    $code,
                    PasswordResetCode::EXPIRES_MINUTES,
                ));
            });
        }

        return response()->json([
            'data' => [
                'expires_in_minutes' => PasswordResetCode::EXPIRES_MINUTES,
            ],
            'message' => 'If an active account exists for that email, a 6-digit reset code has been sent.',
        ], 200);
    }

    /**
     * Validate the 6-digit OTP, update the password, revoke all tokens, and clear login lockouts.
     */
    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->validated('email')));
        $submittedCode = (string) $request->validated('code');
        $newPassword = (string) $request->validated('password');

        return DB::transaction(function () use ($email, $submittedCode, $newPassword): JsonResponse {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();

            if (! $user || ! $this->isEligibleAccount($user)) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'code' => ['Reset code is invalid or has expired. Please request a new one.'],
                    ],
                ], 422);
            }

            $record = PasswordResetCode::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $record || $record->expires_at->isPast() || $record->attempts >= PasswordResetCode::MAX_ATTEMPTS) {
                if ($record && $record->used_at === null) {
                    $record->forceFill(['used_at' => now()])->save();
                }

                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'code' => ['Reset code is invalid or has expired. Please request a new one.'],
                    ],
                ], 422);
            }

            if (! Hash::check($submittedCode, $record->code_hash)) {
                $attempts = $record->attempts + 1;
                $exhausted = $attempts >= PasswordResetCode::MAX_ATTEMPTS;

                $record->forceFill([
                    'attempts' => $attempts,
                    'used_at' => $exhausted ? now() : null,
                ])->save();

                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'code' => [
                            $exhausted
                                ? 'Too many invalid attempts. Please request a new reset code.'
                                : 'Invalid reset code.',
                        ],
                    ],
                ], 422);
            }

            $record->forceFill(['used_at' => now()])->save();

            $user->forceFill([
                'password' => $newPassword,
                'must_change_password' => false,
            ])->save();

            // Revoke every active Sanctum token so old sessions cannot remain signed in.
            $user->tokens()->delete();
            $this->loginLockout->clear($user->email);

            ActivityLogger::log(
                $user,
                'password_reset',
                'auth',
                "Password reset completed for user #{$user->id}.",
            );

            return response()->json([
                'data' => null,
                'message' => 'Password reset successfully. Please sign in with your new password.',
            ], 200);
        });
    }

    private function isEligibleAccount(User $user): bool
    {
        return $user->is_active
            && ! $user->isArchived()
            && ! $user->isSoftDeleted()
            && ! $user->isAnonymized();
    }
}
