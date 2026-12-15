<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\Cpf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\GooglePlayReviewAccess;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        if (is_string($request->input('cpf'))) {
            $request->merge(['cpf' => Cpf::normalize($request->input('cpf'))]);
        }
        $data = $request->validate([
            'name' => ['required','string','max:160'],
            'cpf' => ['bail','required','string',new Cpf,'unique:users,cpf'],
            'email' => ['required','email','unique:users,email'],
            'phone' => ['required','string','max:20'],
            'password' => ['required','string','min:10'],
        ]);

        $data['phone'] = preg_replace('/\D+/', '', $data['phone']);
        $data['email'] = mb_strtolower(trim($data['email']));

        $user = User::create([
            ...$data,
            'password' => Hash::make($data['password']),
            'kyc_status' => 'pending',
            'risk_score' => 50,
            'reputation_score' => 0,
            'account_status' => 'active',
        ]);
        $this->ensureFreeTrial($user);
        $token = $user->createToken('mobile', ['*'], now()->addDays(30))->plainTextToken;

        return response()->json([
            'token'=>$token,
            'token_type'=>'Bearer',
            'user'=>$user,
            'next'=>'kyc',
            'message'=>'Cadastro criado com Free Trial de 60 dias. Conclua a validação de identidade antes de operar.',
        ], 201);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email'=>['required','email'],
            'password'=>['required','string'],
        ]);

        $user = User::where('email', mb_strtolower(trim($data['email'])))->first();
        abort_unless($user && Hash::check($data['password'], $user->password), 422, 'Credenciais inválidas.');
        abort_unless(($user->account_status ?? 'active') === 'active', 403, 'Esta conta está bloqueada ou em processo de exclusão.');
        $this->ensureFreeTrial($user);

        // Staging-only fictitious members can test business flows without email delivery.
        if (getenv('RAILWAY_ENVIRONMENT_ID') === 'c9885b25-b996-4dce-aa99-9f8bb84f2524'
            && getenv('RAILWAY_SERVICE_ID') === '293548b3-a62c-4709-8894-430d97f1fe56'
            && config('didit.environment') === 'sandbox'
            && ! $user->is_admin
            && $user->kyc_status === 'verified'
            && preg_match('/^sergio\.viniciusf\+fdb-hml-(comprador|vendedor|testemunha)@gmail\.com$/D', $user->email, $match)
            && $user->identity_document === 'FICTICIO-HML-'.$match[1]) {
            return response()->json([
                'two_factor_required'=>false,
                'token'=>$user->createToken('mobile', ['*'], now()->addHours(8))->plainTextToken,
                'token_type'=>'Bearer',
                'user'=>$user,
            ]);
        }

        $challengeId = (string) Str::uuid();
        $reviewPin = GooglePlayReviewAccess::pinFor($user);
        $code = $reviewPin ?? (string) random_int(100000, 999999);
        Cache::put('2fa:'.$challengeId, [
            'user_id'=>$user->id,
            'code'=>$code,
            'attempts'=>0,
            'expires_at'=>($reviewPin ? now()->addDays(config('subscriptions.trial_days',60)) : now()->addMinutes(5))->timestamp,
        ], $reviewPin ? now()->addDays(config('subscriptions.trial_days', 60)) : now()->addMinutes(5));

        if (!$reviewPin) $this->sendTwoFactorCode($user, $code);

        return response()->json([
            'two_factor_required'=>true,
            'challenge_id'=>$challengeId,
            'delivery'=>$reviewPin ? 'review_pin' : 'email',
            'masked_email'=>$this->maskEmail($user->email),
            'expires_in'=>$reviewPin ? 2592000 : 300,
            'message'=>$reviewPin
                ? 'Use o PIN reutilizável fornecido à equipe de revisão do Google Play.'
                : 'Enviamos um código de 6 dígitos para seu e-mail.',
        ]);
    }

    public function verifyTwoFactor(Request $request)
    {
        $data = $request->validate([
            'challenge_id'=>['required','uuid'],
            'code'=>['required','digits:6'],
        ]);

        $cacheKey = '2fa:'.$data['challenge_id'];
        $challenge = Cache::get($cacheKey);
        abort_unless($challenge && (int)($challenge['expires_at'] ?? 0) > now()->timestamp, 422, 'Token inválido ou expirado.');

        $attempts = (int)($challenge['attempts'] ?? 0) + 1;
        if ($attempts > 5) {
            Cache::forget($cacheKey);
            abort(429, 'Muitas tentativas. Faça login novamente.');
        }

        if (!hash_equals((string)$challenge['code'], (string)$data['code'])) {
            $challenge['attempts'] = $attempts;
            Cache::put($cacheKey, $challenge, max(1,(int)$challenge['expires_at'] - now()->timestamp));
            abort(422, 'Token inválido ou expirado.');
        }

        Cache::forget($cacheKey);
        $user = User::findOrFail($challenge['user_id']);
        abort_unless(($user->account_status ?? 'active') === 'active',403,'Esta conta está bloqueada ou em processo de exclusão.');

        return response()->json([
            'token'=>$user->createToken('mobile', ['*'], now()->addDays(30))->plainTextToken,
            'token_type'=>'Bearer',
            'user'=>$user,
        ]);
    }

    public function forgotPassword(Request $request)
    {
        $data = $request->validate(['email'=>['required','email']]);
        $email = mb_strtolower(trim($data['email']));
        $user = User::where('email',$email)->first();
        if ($user) {
            $plain = Str::random(64);
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email'=>$user->email],
                ['token'=>hash('sha256',$plain),'created_at'=>now()]
            );
            $this->sendPasswordResetLink($user, $plain);
        }
        return response()->json(['message'=>'Se o e-mail estiver cadastrado, enviaremos um link de recuperação válido por 30 minutos.']);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'email'=>['required','email'],
            'token'=>['required','string','size:64'],
            'password'=>['required','string','min:10','confirmed'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $row = DB::table('password_reset_tokens')
            ->where('email',$email)
            ->where('created_at','>=',now()->subMinutes(30))
            ->first();
        abort_unless($row && hash_equals($row->token, hash('sha256',$data['token'])), 422, 'Link inválido ou expirado. Solicite uma nova recuperação.');
        $user = User::where('email',$email)->firstOrFail();
        $user->update(['password'=>Hash::make($data['password'])]);
        $user->tokens()->delete();
        DB::table('password_reset_tokens')->where('email',$email)->delete();
        return response()->json(['message'=>'Senha redefinida. Faça login novamente.']);
    }

    public function me(Request $request)
    {
        return response()->json($request->user()->load(['subscriptions' => fn ($q) => $q->with('plan')->latest()]));
    }

    public function updateQualification(Request $request)
    {
        $data = $request->validate([
            'identity_document'=>['required','string','max:40'], 'birth_date'=>['required','date','before:today'],
            'marital_status'=>['required','string','max:40'], 'occupation'=>['required','string','max:120'],
            'nationality'=>['required','string','max:60'], 'address_line'=>['required','string','max:220'],
            'address_number'=>['required','string','max:30'], 'address_complement'=>['nullable','string','max:100'],
            'district'=>['required','string','max:100'], 'city'=>['required','string','max:100'],
            'state'=>['required','string','size:2'], 'postal_code'=>['required','string'],
        ]);
        $data['postal_code'] = preg_replace('/\D+/', '', $data['postal_code']);
        abort_unless(strlen($data['postal_code']) === 8, 422, 'Informe um CEP válido.');
        $data['state'] = strtoupper($data['state']);
        $request->user()->update($data);
        return response()->json($request->user()->fresh());
    }

    public function lookupUser(Request $request)
    {
        $data = $request->validate(['query'=>['required','string','min:2','max:255']]);
        $query = trim($data['query']);
        $digits = preg_replace('/\D+/', '', $query);
        $normalizedPhoneSql = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), '(', ''), ')', ''), '-', ''), ' ', ''), '.', '')";

        $demoEmails = [
            'carlos.hml@fiodobigode.com.br',
            'mariana.hml@fiodobigode.com.br',
            'rafael.hml@fiodobigode.com.br',
            config('google_play_review.seller.email'),
            config('google_play_review.buyer.email'),
        ];

        $users = User::query()
            ->whereNotIn('email', $demoEmails)
            ->where('is_admin', false)
            ->where('account_status', 'active')
            ->where('id', '!=', $request->user()->id)
            ->where(function ($builder) use ($query, $digits, $normalizedPhoneSql) {
                if (filter_var($query, FILTER_VALIDATE_EMAIL)) {
                    $builder->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower($query)]);
                    return;
                }

                if (strlen($digits) === 11) {
                    $builder->where('cpf', $digits)
                        ->orWhereRaw($normalizedPhoneSql.' = ?', [$digits])
                        ->orWhereRaw($normalizedPhoneSql.' = ?', ['55'.$digits]);
                    return;
                }

                if (strlen($digits) >= 10) {
                    $builder->whereRaw($normalizedPhoneSql.' = ?', [$digits])
                        ->orWhereRaw($normalizedPhoneSql.' = ?', ['55'.$digits]);
                    return;
                }

                // Texto livre é sempre tratado como nome. Sem este filtro, a
                // consulta retornava o primeiro usuário ativo da base.
                $name = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($query));
                $builder->whereRaw('LOWER(TRIM(name)) LIKE ?', ['%'.$name.'%']);
            })
            ->orderBy('name')
            ->limit(10)
            ->get();

        $results = $users->map(fn (User $user) => [
            'id'=>$user->id,
            'name'=>$user->name,
            'email'=>$user->email,
            'phone'=>$user->phone,
            'cpf_masked'=>preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $user->getRawOriginal('cpf')),
            'kyc_status'=>$user->kyc_status,
        ])->values();

        return response()->json([
            'exists'=>$results->isNotEmpty(),
            'user'=>$results->first(),
            'users'=>$results,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();
        return response()->noContent();
    }

    private function sendTwoFactorCode(User $user, string $code): void
    {
        abort_unless(env('RESEND_API_KEY'), 503, 'Envio do código de acesso temporariamente indisponível.');

        Http::withToken(env('RESEND_API_KEY'))
            ->acceptJson()
            ->post('https://api.resend.com/emails', [
                'from'=>'Fio do Bigode <naoresponda@nofiodobigode.app.br>',
                'to'=>[$user->email],
                'subject'=>'Seu código de acesso ao Fio do Bigode',
                'html'=>"<div style='font-family:Arial,sans-serif;max-width:560px;margin:auto'><h2>Confirme seu acesso</h2><p>Use o código abaixo para entrar:</p><div style='font-size:32px;font-weight:bold;letter-spacing:8px;padding:20px;background:#f5f2ea;text-align:center'>{$code}</div><p>O código expira em 5 minutos e só pode ser usado uma vez.</p><p style='font-size:12px;color:#777'>Se você não tentou entrar, ignore esta mensagem.</p></div>",
            ])
            ->throw();
    }

    private function sendPasswordResetLink(User $user, string $token): void
    {
        abort_unless(env('RESEND_API_KEY'), 503, 'Recuperação de senha temporariamente indisponível.');

        $url = 'https://amused-strength-staging.up.railway.app/app.html?reset='.
            rawurlencode($token).'&email='.rawurlencode($user->email);
        $name = e($user->name);
        $safeUrl = e($url);

        Http::withToken(env('RESEND_API_KEY'))
            ->acceptJson()
            ->post('https://api.resend.com/emails', [
                'from'=>'Fio do Bigode <naoresponda@nofiodobigode.app.br>',
                'to'=>[$user->email],
                'subject'=>'Redefina sua senha do Fio do Bigode',
                'html'=>"<div style='font-family:Arial,sans-serif;max-width:560px;margin:auto'><h2>Redefinição de senha</h2><p>Olá, {$name}.</p><p>Recebemos uma solicitação para redefinir sua senha.</p><p style='margin:28px 0'><a href='{$safeUrl}' style='background:#111;color:#fff;padding:14px 20px;border-radius:10px;text-decoration:none;font-weight:bold'>Criar nova senha</a></p><p>O link expira em 30 minutos e só pode ser usado uma vez.</p><p style='font-size:12px;color:#777'>Se você não solicitou a recuperação, ignore esta mensagem. Sua senha continua a mesma.</p></div>",
            ])
            ->throw();
    }

    private function ensureFreeTrial(User $user): void
    {
        DB::transaction(function () use ($user): void {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            // Um trial vencido nunca é renovado automaticamente ao entrar novamente.
            if ($user->subscriptions()->exists()) return;

            $planId = DB::table('plans')->where('slug','trial')->value('id');
            if (!$planId) return;
            DB::table('subscriptions')->insert([
                'user_id'=>$user->id,'plan_id'=>$planId,'status'=>'trial',
                'trial_ends_at'=>now()->addDays(config('subscriptions.trial_days', 60)),'current_period_ends_at'=>now()->addDays(config('subscriptions.trial_days', 60)),
                'gateway'=>null,'external_id'=>null,'created_at'=>now(),'updated_at'=>now(),
            ]);
        });
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));
        return $visible.str_repeat('*', max(2, mb_strlen($local)-2)).'@'.$domain;
    }
}
