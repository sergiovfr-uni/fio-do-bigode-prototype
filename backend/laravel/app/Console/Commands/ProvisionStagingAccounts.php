<?php

namespace App\Console\Commands;

use App\Models\LegalPartner;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ProvisionStagingAccounts extends Command
{
    protected $signature = 'homologacao:usuarios {email : Caixa de email sob seu controle, com suporte a aliases +}';
    protected $description = 'Cria contas fictícias para testes exclusivamente no Railway de homologação';

    public function handle(): int
    {
        if (getenv('RAILWAY_ENVIRONMENT_ID') !== 'c9885b25-b996-4dce-aa99-9f8bb84f2524'
            || getenv('RAILWAY_SERVICE_ID') !== '293548b3-a62c-4709-8894-430d97f1fe56'
            || config('didit.environment') !== 'sandbox') {
            $this->error('Comando restrito ao serviço Railway de homologação com Didit sandbox.');
            return self::FAILURE;
        }
        $email = strtolower(trim($this->argument('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || str_contains($email, '+')) {
            $this->error('Informe o endereço principal de uma caixa que aceite aliases +.');
            return self::FAILURE;
        }
        [$local, $domain] = explode('@', $email, 2);
        $alias = fn ($role) => "$local+fdb-hml-$role@$domain";
        $roles = ['admin' => 'Administrador HML', 'comprador' => 'Comprador HML', 'vendedor' => 'Vendedor HML', 'testemunha' => 'Testemunha HML'];
        $results = DB::transaction(function () use ($roles, $alias) {
            $rows = [];
            $memberPlan = Plan::where('slug', 'ouro')->where('audience', 'user')->where('active', true)->firstOrFail();
            foreach ($roles as $role => $name) {
                $address = $alias($role);
                if (User::where('email', $address)->exists()) {
                    $rows[] = [$role, $address, 'Já existe; preservada'];
                    continue;
                }
                $i = 0;
                do {
                    $cpf = (string) (987650000 + $i++);
                    for ($digit = 0; $digit < 2; $digit++) {
                        $sum = 0;
                        foreach (str_split($cpf) as $position => $value) {
                            $sum += (int) $value * (strlen($cpf) + 1 - $position);
                        }
                        $cpf .= (string) ((11 - $sum % 11) >= 10 ? 0 : (11 - $sum % 11));
                    }
                } while (User::where('cpf', $cpf)->exists());
                $password = 'Hml!'.Str::random(24).'7a';
                $user = User::create([
                    'name' => $name, 'cpf' => $cpf, 'email' => $address,
                    'phone' => '00000'.str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'password' => Hash::make($password),
                    'kyc_status' => $role === 'admin' ? 'not_applicable' : 'verified',
                    'account_status' => 'active', 'risk_score' => 0, 'reputation_score' => 0,
                    'identity_document' => 'FICTICIO-HML-'.$role, 'birth_date' => '1990-01-01',
                    'marital_status' => 'Solteiro(a)', 'occupation' => 'Testador', 'nationality' => 'Brasileira',
                    'address_line' => 'Endereço fictício', 'address_number' => '1', 'district' => 'Teste',
                    'city' => 'Belo Horizonte', 'state' => 'MG', 'postal_code' => '30110000',
                ]);
                $user->forceFill(['is_admin' => $role === 'admin', 'email_verified_at' => now()])->save();
                if ($role !== 'admin') {
                    $user->subscriptions()->create([
                        'plan_id' => $memberPlan->id, 'status' => 'active',
                        'current_period_ends_at' => now()->addYear(), 'gateway' => 'homologation',
                    ]);
                }
                $rows[] = [$role, $address, $password];
            }
            $plan = Plan::firstOrCreate(['slug' => 'hml-juridico'], [
                'audience' => 'legal_partner', 'name' => 'Jurídico fictício HML', 'monthly_price' => 0,
                'active_listing_limit' => 0, 'active_deal_limit' => 0, 'direct_deal_limit' => 0,
                'active' => true, 'admin_only' => true, 'complimentary' => true,
            ]);
            LegalPartner::firstOrCreate(['email' => $alias('juridico')], [
                'office_name' => 'Escritório fictício HML', 'document' => 'FICTICIO-HML', 'contact_name' => 'Jurídico HML',
                'oab' => 'FICTICIO-HML', 'phone' => '00000000000', 'city' => 'Belo Horizonte', 'state' => 'MG',
                'service_regions' => 'MG', 'specialties' => 'Teste', 'status' => 'active', 'plan_id' => $plan->id,
                'plan_snapshot' => $plan->toArray(), 'activation_method' => 'manual', 'activated_at' => now(),
                'access_until' => now()->addYear(), 'consented_at' => now(), 'consent_version' => 'HML',
            ]);
            $rows[] = ['juridico', $alias('juridico'), 'Código por e-mail'];
            return $rows;
        });
        $this->table(['Perfil', 'E-mail', 'Senha (guarde em local privado)'], $results);
        $this->info('Contas fictícias; KYC simulado somente para testes de fluxo. O login continua usando o código por e-mail.');
        return self::SUCCESS;
    }
}
