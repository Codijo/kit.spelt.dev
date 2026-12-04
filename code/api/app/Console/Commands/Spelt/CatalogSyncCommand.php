<?php

namespace App\Console\Commands\Spelt;

use App\Services\Spelt\SpeltClient;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Catálogo comercial do produto no Spelt — confere e grava categoria, tipo de crédito, features e
 * planos a partir de `config/spelt-catalog.php`. Mesmo contrato do `spelt:catalog:sync` do próprio
 * Spelt, aqui pela External API v1 (o produto é Seller lá dentro).
 *
 * Idempotente, por slug. Cria o que falta e alinha sempre o que é ESTRUTURAL: status ativo,
 * categoria do plano, troca pelo próprio cliente, vínculo e franquia ausentes, legados arquivados.
 * Nome, preço, limite e franquia que já existem NÃO são sobrescritos — a tela do Spelt segue
 * podendo editar — e só aparecem como divergência no relatório; `--sync-values` traz de volta à
 * tabela. Rodar sempre primeiro com `--dry-run`.
 *
 * Só chama endpoint de escrita quando algo difere: cada vínculo de feature gravado notifica o plano
 * (`seller.plan.updated`), então a segunda execução sem mudança não pode escrever nada.
 *
 * O alvo é o Spelt de `SPELT_API_URL` com a chave de `SPELT_API_KEY` (`splt_test_` grava no modo de
 * teste). Em produção pede confirmação; `--force` pula. Sem transação: é remoto — se parar no meio,
 * rodar de novo continua de onde parou.
 */
class CatalogSyncCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'spelt:catalog:sync
        {--dry-run     : Mostra o que mudaria, sem gravar}
        {--sync-values : Sobrescreve nome, preço, limite e franquia divergentes com os da tabela}
        {--force       : Não pede confirmação em produção}';

    protected $description = 'Cria/confere no Spelt o catálogo do produto (config/spelt-catalog.php): categoria, crédito, features e planos.';

    private SpeltClient $spelt;

    private bool $dryRun = false;

    private bool $syncValues = false;

    /** @var array<int, array{string, string}> */
    private array $report = [];

    public function handle(SpeltClient $spelt): int
    {
        // A instância do command é reaproveitada no mesmo processo (Artisan::call, testes): zerar.
        $this->spelt = $spelt;
        $this->report = [];
        $this->dryRun = (bool) $this->option('dry-run');
        $this->syncValues = (bool) $this->option('sync-values');

        if ((string) config('services.spelt.url') === '' || (string) config('services.spelt.api_key') === '') {
            $this->error('SPELT_API_URL e SPELT_API_KEY precisam estar preenchidos no .env.');

            return self::FAILURE;
        }

        $catalog = (array) config('spelt-catalog');

        if ($problems = $this->catalogProblems($catalog)) {
            array_map(fn (string $problem) => $this->error($problem), $problems);

            return self::FAILURE;
        }

        if (! $this->dryRun && ! $this->confirmToProceed('Catálogo do Spelt de PRODUÇÃO ('.config('services.spelt.url').')')) {
            return self::FAILURE;
        }

        try {
            $categoryId = $this->syncCategory($catalog['category'] ?? null);
            $creditTypeId = $this->syncCreditType($catalog['credit_type'] ?? null);
            $featureIds = $this->syncFeatures($catalog['features'] ?? []);
            $this->syncPlans($catalog, $categoryId, $creditTypeId, $featureIds);
            $this->archiveLegacy($catalog['legacy'] ?? []);
        } catch (RuntimeException $e) {
            // O que já foi gravado antes da falha fica no relatório — rodar de novo continua dali.
            if ($this->report !== []) {
                $this->table(['Ação', 'Detalhe'], $this->report);
            }

            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->renderReport();

        return self::SUCCESS;
    }

    /** Tabela incompleta não chega ao Spelt: plano sem uma feature ficaria com limite 0 sem ninguém notar. */
    private function catalogProblems(array $catalog): array
    {
        if (($catalog['plans'] ?? []) === []) {
            return ['config/spelt-catalog.php não define nenhum plano. Preencha o catálogo do produto.'];
        }

        $features = array_keys($catalog['features'] ?? []);
        $problems = [];

        foreach ($catalog['plans'] as $slug => $plan) {
            $declared = array_keys($plan['features'] ?? []);

            if ($missing = array_diff($features, $declared)) {
                $problems[] = "Plano {$slug} sem valor para: ".implode(', ', $missing).'.';
            }

            if ($unknown = array_diff($declared, $features)) {
                $problems[] = "Plano {$slug} declara feature fora de `features`: ".implode(', ', $unknown).'.';
            }
        }

        return $problems;
    }

    /** Categoria: é o que faz o produto aparecer no portal Customer, com `app_url` como link de acesso. */
    private function syncCategory(?array $category): ?string
    {
        if (! $category) {
            $this->note('aviso', 'sem categoria configurada — o produto NÃO aparece no portal Customer');

            return null;
        }

        $slug = $category['slug'];

        // Valor de env vazio não é enviado: gravaria null por cima do que a tela preencheu.
        $expected = array_filter([
            'name' => $category['name'] ?? null,
            'description' => $category['description'] ?? null,
            'color' => $category['color'] ?? null,
            'app_url' => $category['app_url'] ?? null,
            'icon_url' => $category['icon_url'] ?? null,
            'group_name' => $category['group_name'] ?? null,
            'show_on_dashboard' => (bool) ($category['show_on_dashboard'] ?? true),
            'dashboard_order' => (int) ($category['dashboard_order'] ?? 0),
        ], fn ($value) => $value !== null);

        if (! isset($expected['app_url'])) {
            $this->note('aviso', 'categoria sem app_url (PRODUCT_PLATFORM_URL vazio) — o card aparece sem link de acesso');
        }

        $current = $this->index('plan-category')[$slug] ?? null;

        if (! $current) {
            $this->note('criar categoria', $slug);

            return $this->write("criar a categoria {$slug}", fn () => $this->spelt->createCatalogItem(
                'plan-category',
                $expected + ['slug' => $slug, 'status' => 'active'],
            ))['id'] ?? null;
        }

        $this->reactivate('categoria', 'plan-category', $current);
        $this->syncFields("categoria {$slug}", 'plan-category', $current, $expected);

        return $current['id'];
    }

    /** Tipo de crédito: só cria — a External API não tem update dele; ajuste de nome é na tela. */
    private function syncCreditType(?array $creditType): ?string
    {
        if (! $creditType) {
            return null;
        }

        if ($current = $this->index('credit-type')[$creditType['slug']] ?? null) {
            return $current['id'];
        }

        $this->note('criar tipo de crédito', $creditType['slug']);

        return $this->write("criar o tipo de crédito {$creditType['slug']}", fn () => $this->spelt->createCatalogItem(
            'credit-type',
            $creditType + ['status' => 'active'],
        ))['id'] ?? null;
    }

    /** @return array<string, string|null> slug => id (null no dry-run, para feature ainda não criada) */
    private function syncFeatures(array $features): array
    {
        $index = $this->index('plan-feature');
        $ids = [];

        foreach ($features as $slug => $feature) {
            $expected = ['name' => $feature['name'] ?? $slug, 'description' => $feature['description'] ?? null];
            $current = $index[$slug] ?? null;

            if (! $current) {
                $this->note('criar feature', $slug);
                $ids[$slug] = $this->write("criar a feature {$slug}", fn () => $this->spelt->createCatalogItem(
                    'plan-feature',
                    $expected + ['slug' => $slug, 'default_value' => 0, 'status' => 'active'],
                ))['id'] ?? null;

                continue;
            }

            $this->reactivate('feature', 'plan-feature', $current);
            $this->syncFields("feature {$slug}", 'plan-feature', $current, $expected);
            $ids[$slug] = $current['id'];
        }

        return $ids;
    }

    private function syncPlans(array $catalog, ?string $categoryId, ?string $creditTypeId, array $featureIds): void
    {
        $index = $this->index('plan');
        $trial = $catalog['trial'] ?? ['days' => 0, 'credits' => 0];
        $expiryDays = isset($catalog['credit_expiry_days']) ? (int) $catalog['credit_expiry_days'] : null;
        $selfService = $catalog['self_service'] ?? [];

        foreach ($catalog['plans'] as $slug => $plan) {
            $price = isset($plan['price']) ? (float) $plan['price'] : null;
            $pricing = $this->pricingFor($price, (bool) ($plan['popular'] ?? false), $catalog['annual_discount'] ?? null);
            // Validade e configuração próprias do plano por cima das globais (ex.: gratuito com 30 dias e uma compra por cliente).
            $planExpiry = array_key_exists('credit_expiry_days', $plan) ? (int) $plan['credit_expiry_days'] : $expiryDays;
            $settings = array_merge($selfService, (array) ($plan['settings'] ?? []));
            $expected = [
                'name' => $plan['name'] ?? $slug,
                'description' => $plan['description'] ?? null,
                'trial_days' => (int) ($trial['days'] ?? 0),
                'visibility' => $plan['visibility'] ?? 'public',
            ];
            $current = $index[$slug] ?? null;

            if (! $current) {
                $this->note('criar plano', $slug.' ('.$this->priceLabel($price)
                    .') + '.count($plan['features']).' features + '.((int) ($plan['credits'] ?? 0)).' créditos/ciclo');

                $created = $this->write("criar o plano {$slug}", fn () => $this->spelt->createCatalogItem('plan', $expected + [
                    'slug' => $slug,
                    'plan_category_id' => $categoryId,
                    'pricing' => $pricing,
                    'default_price' => $price ?? 0,
                    'default_recurrence' => 'monthly',
                    'setup_fee' => 0,
                    'status' => 'active',
                    'settings' => $settings,
                ]));

                if ($created) {
                    $this->syncPlanFeatures($created['id'], $slug, $plan['features'], $featureIds);
                    $this->syncCreditGrant($created['id'], $slug, $plan, $trial, $creditTypeId, $planExpiry);
                }

                continue;
            }

            $this->reactivate('plano', 'plan', $current);

            if ($categoryId && ! $current['plan_category_id']) {
                $this->note('vincular plano à categoria', $slug);
                $this->write("vincular o plano {$slug} à categoria", fn () => $this->spelt->updateCatalogItem('plan', $current['id'], ['plan_category_id' => $categoryId]));
            }

            $this->syncSettings($slug, $current, $settings);
            $this->syncFields("plano {$slug}", 'plan', $current, $expected);

            if ($this->pricingDiffers($current['pricing'] ?? [], $pricing)) {
                $this->syncOrWarn(
                    "plano {$slug}: preço R$ ".($current['default_price'] ?? '—').' ≠ '.$this->priceLabel($price),
                    fn () => $this->spelt->updateCatalogItem('plan', $current['id'], ['pricing' => $pricing, 'default_price' => $price ?? 0]),
                );
            }

            $this->syncPlanFeatures($current['id'], $slug, $plan['features'], $featureIds);
            $this->syncCreditGrant($current['id'], $slug, $plan, $trial, $creditTypeId, $planExpiry);
        }
    }

    /** Como o preço aparece no relatório: sob contrato, gratuito ou o mensal. */
    private function priceLabel(?float $price): string
    {
        return match (true) {
            $price === null => 'sob contrato',
            $price <= 0 => 'gratuito',
            default => 'R$ '.number_format($price, 2, ',', '.').'/mês',
        };
    }

    /**
     * Configuração do plano que é regra, não valor de tabela: a troca pelo próprio cliente (o portal Customer
     * recusa a troca se o plano de destino não permitir) e o limite de compras (`max_purchases_per_customer`,
     * uma assinatura gratuita por cliente). Entra sempre, sem `--sync-values`. Mescla: o PUT substitui o JSON
     * inteiro e apagaria o que só a tela configura.
     */
    private function syncSettings(string $slug, array $current, array $expected): void
    {
        if ($expected === []) {
            return;
        }

        if (! array_key_exists('settings', $current)) {
            $this->note('aviso', "plano {$slug}: o Spelt não expõe `settings` — configuração do plano não conferida");

            return;
        }

        $settings = $current['settings'] ?? [];

        if (array_intersect_key($settings, $expected) == $expected) {
            return;
        }

        $this->note('configuração do plano', "{$slug}: ".implode(', ', array_keys($expected)));
        $this->write("gravar a configuração do plano {$slug}", fn () => $this->spelt->updateCatalogItem(
            'plan',
            $current['id'],
            ['settings' => array_merge($settings, $expected)],
        ));
    }

    /** @param  array<string, string|null>  $featureIds */
    private function syncPlanFeatures(string $planId, string $planSlug, array $values, array $featureIds): void
    {
        $linked = collect($this->read("ler as features do plano {$planSlug}", fn () => $this->spelt->listPlanFeatures($planId)))->keyBy('slug');

        foreach ($values as $featureSlug => $value) {
            $featureId = $featureIds[$featureSlug] ?? null;
            $current = $linked->get($featureSlug);
            $link = fn (string $customValue) => fn () => $this->spelt->linkPlanFeature($planId, (string) $featureId, $customValue);

            if (! $current) {
                $this->note('vincular', "{$planSlug} ← {$featureSlug} = {$value}");
                $this->write("vincular {$featureSlug} ao plano {$planSlug}", $link((string) $value));

                continue;
            }

            $differs = $current['custom_value'] === null || (float) $current['custom_value'] !== (float) $value;
            $inactive = ($current['status'] ?? 'active') !== 'active';

            if ($differs) {
                $this->syncOrWarn("{$planSlug} ← {$featureSlug}: ".($current['custom_value'] ?? '—')." ≠ {$value}", $link((string) $value));
            }

            // O alinhamento acima já grava `status = active`; aqui só o caso em que ele não rodou.
            if ($inactive && ! ($differs && $this->syncValues)) {
                $this->note('reativar vínculo', "{$planSlug} ← {$featureSlug}");
                $this->write("reativar {$featureSlug} no plano {$planSlug}", $link((string) ($current['custom_value'] ?? $value)));
            }
        }
    }

    /**
     * Franquia recorrente + cortesia do trial. Sem franquia o pagante recebe 0/ciclo e trava assim que
     * o trial acaba (spec §8.6). `expiry_days` vai sempre no upsert — o Spelt zera o que não vier —:
     * o da tabela ao criar/alinhar, o atual ao só reativar. Sem validade na tabela, mantém a do Spelt.
     */
    private function syncCreditGrant(string $planId, string $planSlug, array $plan, array $trial, ?string $creditTypeId, ?int $expiryDays): void
    {
        $quantity = (int) ($plan['credits'] ?? 0);

        if (! $creditTypeId || $quantity <= 0) {
            return;
        }

        $trialCredits = (int) ($trial['credits'] ?? 0);
        $expectedTrial = $trialCredits > 0
            ? ['trial_mode' => 'fixed', 'trial_value' => $trialCredits]
            : ['trial_mode' => 'none', 'trial_value' => null];

        $grant = collect($this->read("ler a franquia do plano {$planSlug}", fn () => $this->spelt->listPlanCreditGrants($planId)))
            ->firstWhere('credit_type_id', $creditTypeId);

        $currentExpiry = (int) ($grant['expiry_days'] ?? 0);
        $expectedExpiry = $expiryDays ?? $currentExpiry;

        $upsert = fn (int $qty, int $expiry, array $trialFields) => fn () => $this->spelt->upsertPlanCreditGrant($planId, [
            'credit_type_id' => $creditTypeId,
            'quantity' => $qty,
            'expiry_days' => $expiry,
            'status' => 'active',
        ] + $trialFields);

        if (! $grant) {
            $this->note('franquia', "{$planSlug}: {$quantity} créditos/ciclo, validade ".$this->expiryLabel($expectedExpiry)
                .($trialCredits > 0 ? ", {$trialCredits} no trial" : ''));
            $this->write("criar a franquia do plano {$planSlug}", $upsert($quantity, $expectedExpiry, $expectedTrial));

            return;
        }

        $currentTrial = ['trial_mode' => $grant['trial_mode'] ?? 'none', 'trial_value' => $grant['trial_value'] ?? null];
        $differs = (int) $grant['quantity'] !== $quantity || $currentExpiry !== $expectedExpiry || $currentTrial != $expectedTrial;

        if ($differs) {
            $this->syncOrWarn(
                "franquia {$planSlug}: {$grant['quantity']} (validade ".$this->expiryLabel($currentExpiry).", trial {$currentTrial['trial_value']})"
                ." ≠ {$quantity} (validade ".$this->expiryLabel($expectedExpiry).', trial '.($expectedTrial['trial_value'] ?? '—').')',
                $upsert($quantity, $expectedExpiry, $expectedTrial),
            );
        }

        if (($grant['status'] ?? 'active') !== 'active' && ! ($differs && $this->syncValues)) {
            $this->note('reativar franquia', $planSlug);
            $this->write("reativar a franquia do plano {$planSlug}", $upsert((int) $grant['quantity'], $currentExpiry, $currentTrial));
        }
    }

    private function expiryLabel(int $days): string
    {
        return $days > 0 ? "{$days}d" : 'sem expiração';
    }

    /** Arquiva (não exclui): quem já assina um plano legado segue nele. */
    private function archiveLegacy(array $legacy): void
    {
        foreach (['plan' => $legacy['plans'] ?? [], 'plan-feature' => $legacy['features'] ?? []] as $resource => $slugs) {
            if ($slugs === []) {
                continue;
            }

            $index = $this->index($resource);

            foreach ($slugs as $slug) {
                $current = $index[$slug] ?? null;

                if (! $current || ($current['status'] ?? null) === 'archived') {
                    continue;
                }

                $this->note('arquivar legado', "{$resource} {$slug}");
                $this->write("arquivar {$resource} {$slug}", fn () => $this->spelt->updateCatalogItem($resource, $current['id'], ['status' => 'archived']));
            }
        }
    }

    /** Free só mensal; pagos ganham anual quando há desconto configurado; sob contrato fica sem vitrine. */
    private function pricingFor(?float $monthly, bool $popular, ?float $annualDiscount): array
    {
        if ($monthly === null) {
            return [];
        }

        $pricing = ['monthly' => ['price' => $monthly, 'discount_percentage' => 0, 'active' => true, 'popular' => $popular]];

        if ($annualDiscount !== null && $monthly > 0) {
            $pricing['annual'] = ['price' => $monthly * 12, 'discount_percentage' => $annualDiscount, 'active' => true, 'popular' => false];
        }

        return $pricing;
    }

    /** Confere só as recorrências da tabela — uma criada à parte na tela não conta como divergência. */
    private function pricingDiffers(array $current, array $expected): bool
    {
        foreach ($expected as $recurrence => $tier) {
            $now = $current[$recurrence] ?? null;

            if (! $now
                || (float) ($now['price'] ?? -1) !== (float) $tier['price']
                || (float) ($now['discount_percentage'] ?? 0) !== (float) $tier['discount_percentage']
                || ! ($now['active'] ?? false)
                || (bool) ($now['popular'] ?? false) !== $tier['popular']) {
                return true;
            }
        }

        return false;
    }

    /** Status fora de `active` é estrutural (o item some do portal): alinha sempre. */
    private function reactivate(string $label, string $resource, array $current): void
    {
        if (($current['status'] ?? 'active') === 'active') {
            return;
        }

        $this->note("reativar {$label}", "{$current['slug']} ({$current['status']})");
        $this->write("reativar {$label} {$current['slug']}", fn () => $this->spelt->updateCatalogItem($resource, $current['id'], ['status' => 'active']));
    }

    /** Campo a campo: só os divergentes vão no PUT (update parcial do Spelt). */
    private function syncFields(string $label, string $resource, array $current, array $expected): void
    {
        $diff = array_filter($expected, fn ($value, $key) => ! $this->same($current[$key] ?? null, $value), ARRAY_FILTER_USE_BOTH);

        if ($diff === []) {
            return;
        }

        $detail = collect($diff)
            ->map(fn ($value, $key) => "{$key} ".Str::limit(var_export($current[$key] ?? null, true), 30).' → '.Str::limit(var_export($value, true), 30))
            ->implode('; ');

        $this->syncOrWarn("{$label}: {$detail}", fn () => $this->spelt->updateCatalogItem($resource, $current['id'], $diff));
    }

    private function same(mixed $current, mixed $expected): bool
    {
        if (is_bool($expected)) {
            return (bool) $current === $expected;
        }

        if (is_int($expected) || is_float($expected)) {
            return is_numeric($current) && (float) $current === (float) $expected;
        }

        return (string) $current === (string) $expected;
    }

    /** @return array<string, array> slug => item, com todas as páginas */
    private function index(string $resource): array
    {
        return collect($this->read("listar {$resource}", fn () => $this->spelt->listCatalog($resource)))->keyBy('slug')->all();
    }

    private function syncOrWarn(string $detail, callable $apply): void
    {
        if (! $this->syncValues) {
            $this->note('divergência (mantida)', $detail.' — use --sync-values para alinhar');

            return;
        }

        $this->note('alinhar valor', $detail);
        $this->write('alinhar '.$detail, $apply);
    }

    /** Leitura roda também no dry-run; falha aborta — decidir sem ler criaria duplicata. */
    private function read(string $what, callable $call): array
    {
        $result = $call();

        if ($result === null) {
            throw new RuntimeException("Falha ao {$what}: ".json_encode($this->spelt->lastError(), JSON_UNESCAPED_UNICODE));
        }

        return $result;
    }

    private function write(string $what, callable $call): ?array
    {
        return $this->dryRun ? null : $this->read($what, $call);
    }

    private function note(string $action, string $detail): void
    {
        $this->report[] = [$action, $detail];
    }

    private function renderReport(): void
    {
        if ($this->report === []) {
            $this->info('Catálogo em dia — nada a mudar.');
        } else {
            $this->table(['Ação', 'Detalhe'], $this->report);
        }

        if ($this->dryRun) {
            $this->warn('[DRY-RUN] nada foi gravado.');
        }
    }
}
