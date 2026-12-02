<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    // REGISTER
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        // Kirim email verifikasi
        $user->sendEmailVerificationNotification();

        return response()->json([
            'success' => true,
            'message' => 'Registrasi berhasil. Silakan verifikasi email kamu.',
            'data' => ['user' => $user],
            'user' => $user,
        ], 201);
    }

    // LOGIN
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (!Auth::guard('web')->attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['Email atau password salah.'],
            ]);
        }

        $user = User::where('email', $credentials['email'])->firstOrFail();

        if ($user->suspended_at !== null) {
            Auth::guard('web')->logout();
            return response()->json([
                'success' => false,
                'message' => 'Akun ini sedang ditangguhkan. Hubungi administrator.',
            ], 403);
        }

        $token = $user->createToken('cofund-api')->plainTextToken;
        $userData = $user->toArray();
        $userData['roles'] = $user->roles()->pluck('name')->values();

        return response()->json([
            'success' => true,
            'message' => 'Login berhasil.',
            'data' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'user' => $userData,
            ],
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $userData,
        ]);
    }

    public function logout(Request $request)
    {
        $token = $request->user()->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        } else {
            Auth::guard('web')->logout();
        }

        return response()->json([
            'success' => true,
            'message' => 'Logout berhasil.',
            'data' => null,
        ]);
    }

    public function requestCreatorUpgrade(Request $request)
    {
        $user = $request->user();
        abort_if($user->hasRole('creator') || $user->hasRole('admin'), 409, 'Akun sudah memiliki akses creator.');

        $pending = DB::table('creator_upgrade_requests')
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->exists();

        if (! $pending) {
            DB::table('creator_upgrade_requests')->insert([
                'user_id' => $user->id,
                'status' => 'pending',
                'created_at' => now(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Permintaan upgrade creator tercatat dan menunggu peninjauan admin.',
            'data' => null,
        ], 202);
    }
}
