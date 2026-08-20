<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials)) {
            return response()->json([
                'message' => 'بيانات الدخول غير صحيحة',
                'message_key' => 'auth.invalid_credentials',
            ], 422);
        }

        /** @var User $user */
        $user = Auth::user();

        if (! $user->is_active) {
            Auth::logout();
            return response()->json([
                'message' => 'هذا الحساب معطَّل',
                'message_key' => 'auth.account_disabled',
            ], 422);
        }
        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->getRoleNames(),
            ],
        ]);
    }

    /**
     * 1. إرسال رمز تحقق (OTP) مكون من 6 أرقام عبر البريد الإلكتروني
     */
    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email', 'exists:users,email'],
        ], [
            'email.exists' => 'هذا البريد الإلكتروني غير مسجل لدينا',
        ]);

        // توليد رمز تحقق عشوائي من 6 أرقام
        $code = rand(100000, 999999);

        // حفظ أو تحديث الرمز المشفر في جدول password_reset_tokens
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $request->email],
            [
                'token' => Hash::make($code),
                'created_at' => now(),
            ]
        );

        // طباعة الكود في السجلات storage/logs/laravel.log لتسهيل التجربة المحلية
        Log::info("Reset Password Code for {$request->email}: {$code}");

        // إرسال البريد الإلكتروني الفعلي
        try {
            Mail::raw("رمز إعادة تعيين كلمة المرور الخاص بك هو: {$code}\n\nهذا الرمز صالح لمدة 60 دقيقة فقط.", function ($message) use ($request) {
                $message->to($request->email)
                        ->subject('رمز إعادة تعيين كلمة المرور');
            });
        } catch (\Exception $e) {
            Log::error("فشل إرسال البريد الإلكتروني: " . $e->getMessage());
            return response()->json([
                'message' => 'تعذر إرسال البريد الإلكتروني، يرجى التأكد من إعدادات خادم البريد (SMTP) في ملف .env',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => 'تم إرسال رمز التحقق إلى بريدك الإلكتروني بنجاح',
            'message_key' => 'auth.otp_sent',
            'code_for_dev' => $code, // إظهار الكود في الاستجابة فقط أثناء مرحلة التطوير
        ], 200);
    }

    /**
     * 2. تأكيد الرمز وتنفيذ إعادة تعيين كلمة المرور الجديدة
     */
    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'numeric', 'digits:6'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $record = DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->first();

        // التأكد من وجود السجل وصحة الرمز المدخل
        if (! $record || ! Hash::check($request->code, $record->token)) {
            return response()->json([
                'message' => 'رمز التحقق غير صحيح أو منتهي الصلاحية',
                'message_key' => 'auth.invalid_code',
            ], 422);
        }

        // التأكد من عدم تجاوز الرمز مدة 60 دقيقة
        if (now()->subMinutes(60)->gt($record->created_at)) {
            return response()->json([
                'message' => 'انتهت صلاحية رمز التحقق، يرجى طلب رمز جديد',
                'message_key' => 'auth.code_expired',
            ], 422);
        }

        // تحديث كلمة المرور وحفظها
        $user = User::where('email', $request->email)->first();
        if ($user) {
            $user->forceFill([
                'password' => Hash::make($request->password),
            ])->save();
        }

        // حذف الرمز المستعمل
        DB::table('password_reset_tokens')->where('email', $request->email)->delete();

        return response()->json([
            'message' => 'تم إعادة تعيين كلمة المرور بنجاح، يمكنك الآن تسجيل الدخول',
            'message_key' => 'auth.password_reset_success',
        ], 200);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'تم تسجيل الخروج', 'message_key' => 'auth.logout_success']);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->getRoleNames(),
        ]);
    }
}