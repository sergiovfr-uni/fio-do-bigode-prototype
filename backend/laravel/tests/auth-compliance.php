<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, static function (): void {
    config(['cache.default' => 'array', 'cache.stores.array' => ['driver' => 'array']]);
});
$app->make(ConsoleKernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
    'didit.api_url' => 'https://didit.example.test',
    'didit.api_key' => 'local-test-only',
    'didit.workflow_id' => 'local-workflow',
]);
DB::purge('sqlite');
Http::preventStrayRequests();

foreach ([
    '2026_08_19_000001_create_mvp_core_tables.php',
    '2026_08_20_000005_create_personal_access_tokens_table.php',
    '2026_08_20_000006_add_direct_deal_invites_and_account_lifecycle.php',
    '2026_08_22_000010_create_deal_witnesses_table.php',
    '2026_08_26_000025_create_didit_kyc_sessions.php',
    '2026_08_26_000029_create_deal_ratings_table.php',
] as $migration) {
    (require __DIR__.'/../database/migrations/'.$migration)->up();
}

function callApi(string $method, string $path, array $body = [], ?string $token = null): array
{
    app('auth')->forgetGuards();
    $request = Request::create('/api/v1'.$path, $method, [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        ...($token ? ['HTTP_AUTHORIZATION' => 'Bearer '.$token] : []),
    ], json_encode((object) $body));
    $kernel = app(HttpKernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return [$response->getStatusCode(), json_decode($response->getContent(), true)];
}

function check(bool $condition, string $description): void
{
    if (! $condition) {
        fwrite(STDERR, "FAIL: $description\n");
        exit(1);
    }
    echo "PASS: $description\n";
}

foreach ([
    '/auth/login' => 'email',
    '/auth/register' => 'name',
    '/auth/forgot-password' => 'email',
    '/auth/reset-password' => 'email',
    '/auth/2fa/verify' => 'challenge_id',
] as $route => $field) {
    [$code, $body] = callApi('POST', $route);
    check($code === 422 && preg_match('/obrigat|Informe/u', $body['errors'][$field][0] ?? '')
        && ! str_contains($body['message'] ?? '', 'validation.'), "$route localiza os campos obrigatórios");
}

[$code, $body] = callApi('GET', '/me');
check($code === 401 && ($body['message'] ?? null) === 'Autenticação necessária.', 'Acesso sem sessão recebe mensagem em português');
for ($attempt = 0; $attempt < 5; $attempt++) {
    [$code, $body] = callApi('POST', '/auth/login');
}
check($code === 429 && str_contains($body['message'] ?? '', 'Muitas tentativas'), 'Limite de tentativas recebe mensagem em português');

$credentials = [
    'name' => 'Conta de teste local', 'email' => 'cpf-check@example.test',
    'phone' => '31999999999', 'password' => 'Teste-local-123!',
];
foreach (['111.111.111-11', '529.982.247-26'] as $invalid) {
    [$code, $body] = callApi('POST', '/auth/register', $credentials + ['cpf' => $invalid]);
    check($code === 422 && str_contains($body['errors']['cpf'][0] ?? '', 'CPF'), 'Cadastro rejeita CPF com formato válido e dígitos inválidos');
}
[$code, $body] = callApi('POST', '/auth/register', $credentials + ['cpf' => '529.982.247-25']);
$user = User::where('email', $credentials['email'])->first();
check($code === 201 && $user && $user->getRawOriginal('cpf') === '52998224725', 'Cadastro aceita e normaliza CPF válido');
$token = $body['token'];

$buyer = User::create([...$credentials, 'email' => 'buyer@example.test', 'cpf' => '00000000001']);
$dealId = DB::table('deals')->insertGetId([
    'public_id' => (string) Str::uuid(), 'seller_id' => $user->id, 'buyer_id' => $buyer->id,
    'status' => 'witnesses_pending', 'total_amount' => 100,
]);
[$code, $body] = callApi('POST', "/deals/$dealId/witnesses", ['witnesses' => [[
    'name' => 'Testemunha de teste', 'email' => 'witness@example.test', 'cpf' => '111.111.111-11',
]]], $token);
check($code === 422 && str_contains($body['errors']['witnesses.0.cpf'][0] ?? '', 'CPF'), 'Testemunha inválida é rejeitada pelo endpoint');

$callback = null;
Http::fake([
    'didit.example.test/v3/session/' => function ($request) use (&$callback) {
        $callback = $request['callback'];

        return Http::response(['session_id' => 'local-session', 'url' => 'https://didit.example.test/verify']);
    },
    'didit.example.test/v3/session/local-session/decision/' => Http::response(['status' => 'In Review']),
]);
[$code, $body] = callApi('POST', '/kyc/didit/start', [], $token);
check($code === 201 && ($body['session_id'] ?? null) === 'local-session'
    && $callback === config('didit.callback_url'), 'KYC cria sessão e envia callback à Didit simulada');
[$code, $body] = callApi('GET', '/kyc/didit/status', [], $token);
check($code === 200 && ($body['kyc_status'] ?? null) === 'review'
    && ($body['session']['status'] ?? null) === 'In Review', 'KYC retorna andamento da Didit simulada');

[$code, $body] = callApi('POST', '/compliance/account-deletion', ['reason' => 'Conta descartável de teste'], $token);
check($code === 202 && ($body['status'] ?? null) === 'deletion_pending'
    && DB::table('account_deletion_requests')->where('user_id', $user->id)->where('status', 'pending')->exists()
    && ! $user->tokens()->exists(), 'Exclusão autentica, registra a solicitação local e revoga o token');
