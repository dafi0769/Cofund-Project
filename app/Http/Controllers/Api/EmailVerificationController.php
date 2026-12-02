<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

class EmailVerificationController extends Controller
{
    // VERIFIKASI EMAIL
    public function verify(Request $request, $id, $hash)
    {
        $user = User::findOrFail($id);

        // Periksa hash email
        if (!hash_equals(
            sha1($user->getEmailForVerification()),
            (string) $hash
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Link verifikasi tidak valid.',
            ], 403);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'success' => true,
                'message' => 'Email sudah diverifikasi sebelumnya.',
                'data' => null,
            ]);
        }

        $user->markEmailAsVerified();

        return response()->json([
            'success' => true,
            'message' => 'Email berhasil diverifikasi.',
            'data' => null,
        ]);
    }

    // KIRIM ULANG EMAIL VERIFIKASI
    public function resend(Request $request)
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'success' => true,
                'message' => 'Email kamu sudah terverifikasi.',
                'data' => null,
            ]);
        }

        $user->sendEmailVerificationNotification();

        return response()->json([
            'success' => true,
            'message' => 'Link verifikasi berhasil dikirim ulang.',
            'data' => null,
        ]);
    }
}
