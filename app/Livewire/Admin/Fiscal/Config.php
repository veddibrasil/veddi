<?php

namespace App\Livewire\Admin\Fiscal;

use App\Exceptions\FocusNfeCompanyRegistrationException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Services\Fiscal\FiscalNoteService;
use App\Services\Fiscal\FocusNfeService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

class Config extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;
    use WithFileUploads;

    public int $crt = 1;

    public bool $enabled = false;

    public string $inscricaoEstadual = '';

    public string $provider = 'focus_nfe';

    public string $providerToken = '';

    public bool $hasProviderToken = false;

    public string $nfceSerie = '1';

    public string $nfeSerie = '1';

    /** Liberação da NFC-e com CNPJ nesta filial (FiscalEmissionPolicy). Só depois da contabilidade e da homologação. */
    public bool $nfceCnpjEnabled = false;

    /** NFC-e automática nesta filial (FiscalAutoIssuePolicy): pedido aceito e pago recebe a nota sozinho. Filial nova nasce ligada. */
    public bool $autoIssueEnabled = true;

    /** Filial já tem configuração salva: a tela avisa quando a emissão automática está desligada nela. */
    public bool $hasFiscalConfig = false;

    /** Disjuntor aberto (FiscalAutoIssueMonitor): quando e por quê. Só o servidor muda. */
    #[Locked]
    public ?string $autoIssuePausedAt = null;

    #[Locked]
    public ?string $autoIssuePauseReason = null;

    public $certificateFile = null;

    public bool $hasCertificate = false;

    public string $certificatePassword = '';

    // Travado: gerente com só fiscal.view gravava token/CSC/certificado forjando canManage=true.
    #[Locked]
    public bool $canManage = false;

    public ?string $focusNfeCompanyId = null;

    // CNPJ é da FILIAL selecionada, não da empresa — cada filial pode emitir com um
    // CNPJ próprio. Só fica editável enquanto a filial não tiver um CNPJ válido
    // registrado na Focus NFe (ver hasBranchCnpj).
    public string $branchCnpj = '';

    public bool $hasBranchCnpj = false;

    public string $legalName = '';

    public string $emissionEnvironment = '';

    public string $inscricaoMunicipal = '';

    public string $cscNfceProducao = '';

    public bool $hasCscNfceProducao = false;

    public string $idTokenNfceProducao = '';

    // Escolhe a filial inicialmente exibida. Não substitui emitentes na emissão.
    public bool $isDefault = false;

    // Dados já cadastrados em outras telas (empresa/filial) — exibidos aqui como
    // somente leitura para conferência, sem duplicar o ponto de edição.
    public string $companyName = '';

    public string $companyEmail = '';

    public string $branchAddress = '';

    public string $branchNumber = '';

    public string $branchComplement = '';

    public string $branchNeighborhood = '';

    public string $branchCity = '';

    public string $branchState = '';

    public string $branchCep = '';

    public string $branchPhone = '';

    public bool $hasBranch = false;

    // Cada filial tem sua própria configuração fiscal completa (CNPJ, certificado,
    // token, série) — trocar a filial selecionada troca o registro
    // inteiro carregado/salvo pelo formulário, não só o endereço exibido.
    public ?int $branchId = null;

    /** @var array<int, array{id: int, name: string}> */
    public array $branchOptions = [];

    public function mount(?int $initialBranchId = null): void
    {
        $company = app('current.company');
        $user = auth()->user();

        // Mesmo padrão dos outros add-ons pagos (ver Pdv\Selector, Branches\ServiceCharges):
        // sem isso, uma empresa que nunca contratou o módulo fiscal em Faturamento
        // conseguia registrar CNPJ e certificado real na Focus NFe (inclusive na API de
        // produção — ver baseUrlForRegistration()) mesmo sem pagar pelo módulo. A emissão
        // em si já era bloqueada em FiscalNoteService::issue(), mas só depois do custo/uso
        // já ter sido feito na conta integradora da plataforma.
        abort_unless($company->fiscal_notes_enabled, 403, 'Módulo de nota fiscal não está habilitado para esta empresa.');

        $this->canManage = $user->hasPermission('fiscal.settings', $company);

        // Dados fiscais (CNPJ, certificado) só com fiscal.settings, como no menu: antes qualquer papel abria a tela em modo leitura.
        abort_unless($user->isSuperAdmin() || $this->canManage, 403);

        $this->companyName = $company->name;
        $this->companyEmail = $company->email ?? '';

        $branches = Branch::withModule('fiscal')->withoutGlobalScopes()->where('company_id', $company->id)
            ->when($user->lockedBranchId($company), fn ($query, $id) => $query->whereKey($id))
            ->orderBy('name')->get();
        $this->hasBranch = $branches->isNotEmpty();
        $this->branchOptions = $branches->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->name])->all();

        // Sem filial explícita ainda escolhida, começa pela que já é a config padrão
        // da empresa; sem nenhuma config salva, cai na primeira filial como ponto de
        // partida — o usuário troca no select se precisar.
        $requestedBranch = $initialBranchId ? $branches->firstWhere('id', $initialBranchId) : null;
        $defaultConfig = CompanyFiscalConfig::where('company_id', $company->id)->where('is_default', true)->first();
        $selectedBranch = $requestedBranch ?? ($defaultConfig?->branch_id ? $branches->firstWhere('id', $defaultConfig->branch_id) : null);
        $branch = $selectedBranch ?? $branches->first();

        $this->branchId = $branch?->id;
        $this->loadConfigIntoForm($company, $branch);
    }

    public function updatedBranchId(): void
    {
        $company = app('current.company');
        $branch = Branch::withModule('fiscal')->withoutGlobalScopes()->where('company_id', $company->id)->find($this->branchId);

        abort_unless(auth()->user()->canAccessBranch($company, $branch?->id), 403);

        // Ignora seleção de filial que não pertence à empresa atual (branchId é
        // propriedade pública, então chega do cliente sem garantia de origem) —
        // cai de volta pra primeira filial da empresa em vez de deixar o
        // formulário sem nenhuma filial selecionada.
        if (! $branch) {
            $branch = Branch::withModule('fiscal')->withoutGlobalScopes()->where('company_id', $company->id)->orderBy('name')->first();
            $this->branchId = $branch?->id;
        }

        $this->loadConfigIntoForm($company, $branch);
    }

    /**
     * Popula todo o formulário a partir da config da filial informada (ou reseta
     * pros defaults quando a filial ainda não tem config própria). Compartilhado
     * por mount() e updatedBranchId() — trocar de filial troca o registro inteiro.
     */
    private function loadConfigIntoForm(Company $company, ?Branch $branch): void
    {
        $this->fillBranchAddressFields($branch);

        $config = $branch
            ? CompanyFiscalConfig::where('company_id', $company->id)->where('branch_id', $branch->id)->first()
            : null;

        // Trava só depois que o CNPJ já foi registrado na Focus NFe (não apenas
        // preenchido) — antes disso, corrigir um CNPJ digitado errado não pode
        // exigir suporte, já que a Focus ainda nem conhece esse emissor.
        $this->hasBranchCnpj = $config?->isIssuerLocked() ?? false;
        // Sem CNPJ próprio ainda, sugere o da empresa como ponto de partida (caso
        // comum de filial que opera sob o CNPJ da matriz).
        // Dono cadastrado com CPF não vira sugestão: o campo só aceita CNPJ.
        $ownerDocument = preg_replace('/\D/', '', (string) $company->owner_cpf_cnpj);
        $this->branchCnpj = $branch?->cnpj ?? (strlen($ownerDocument) === 14 ? $ownerDocument : '');
        $this->legalName = $config?->legal_name ?: $company->name;
        $this->emissionEnvironment = $config?->emission_environment ?? '';

        $this->isDefault = $config?->is_default ?? false;

        $this->crt = $config?->crt ?? 1;
        $this->enabled = $config?->enabled ?? false;
        $this->inscricaoEstadual = $config?->inscricao_estadual ?? '';
        $this->inscricaoMunicipal = $config?->inscricao_municipal ?? '';
        $this->provider = $config?->provider ?? 'focus_nfe';
        $this->nfceSerie = (string) ($config?->nfce_serie ?? '1');
        $this->nfeSerie = (string) ($config?->nfe_serie ?? '1');
        $this->nfceCnpjEnabled = (bool) ($config?->nfce_cnpj_enabled ?? false);
        $this->fillAutoIssueState($config);
        $this->hasProviderToken = filled($config?->provider_token);
        $this->hasCertificate = filled($config?->certificate_path);
        $this->hasFiscalConfig = $config !== null;
        $this->focusNfeCompanyId = $config?->focus_nfe_company_id;
        $this->hasCscNfceProducao = filled($config?->csc_nfce_producao);
        $this->idTokenNfceProducao = $config?->id_token_nfce_producao ?? '';

        // Segredos nunca são reexibidos — campo fica em branco mesmo já havendo
        // valor salvo (placeholder na view avisa disso).
        $this->certificateFile = null;
        $this->certificatePassword = '';
        $this->providerToken = '';
        $this->cscNfceProducao = '';
        $this->resetValidation();
    }

    private function fillBranchAddressFields(?Branch $branch): void
    {
        $this->branchAddress = $branch?->address ?? '';
        $this->branchNumber = $branch?->number ?? '';
        $this->branchComplement = $branch?->complement ?? '';
        $this->branchNeighborhood = $branch?->neighborhood ?? '';
        $this->branchCity = $branch?->city ?? '';
        $this->branchState = $branch?->state ?? '';
        $this->branchCep = $branch?->cep ?? '';
        $this->branchPhone = $branch?->phone ?? '';
    }

    public function save(): void
    {
        $company = app('current.company');
        abort_unless($company->fiscal_notes_enabled && auth()->user()->hasPermission('fiscal.settings', $company), 403);

        $this->validate([
            'crt' => ['required', 'integer', 'in:1,2,3,4'],
            'providerToken' => ['nullable', 'string', 'max:255'],
            'nfceSerie' => ['required', 'integer', 'min:1', 'max:999'],
            'nfeSerie' => ['required', 'integer', 'min:1', 'max:999'],
            'nfceCnpjEnabled' => ['boolean'],
            'autoIssueEnabled' => ['boolean'],
            'inscricaoEstadual' => ['nullable', 'string', 'max:50'],
            'inscricaoMunicipal' => ['nullable', 'string', 'max:50'],
            'branchCnpj' => ['nullable', 'string'],
            'legalName' => ['required', 'string', 'max:255'],
            'emissionEnvironment' => ['nullable', 'in:homologacao,producao'],
            'cscNfceProducao' => ['nullable', 'string', 'max:255'],
            'idTokenNfceProducao' => ['nullable', 'string', 'max:20'],
            // extensions (nome do arquivo), não mimes: o finfo não reconhece PKCS12 e devolve
            // application/octet-stream ("bin"), então mimes:pfx,p12 recusava todo .pfx válido.
            // O conteúdo é conferido com a senha em certificatePasswordMatches() antes de ir pra Focus.
            'certificateFile' => ['nullable', 'file', 'extensions:pfx,p12', 'max:2048'],
            'certificatePassword' => ['nullable', 'string', 'max:255'],
        ]);

        // IE é numérica em todos os estados, exceto o literal "ISENTO" usado quando a
        // empresa não tem inscrição — normaliza pontuação/espaço digitados (ex: "123.456.789")
        // pra digits-only, preservando "ISENTO" como está (já usado como default no payload
        // da Focus NFe quando o campo fica em branco, ver registerWithFocusNfe()).
        $ie = trim($this->inscricaoEstadual);
        if ($ie !== '' && mb_strtoupper($ie) !== 'ISENTO') {
            $ie = preg_replace('/\D/', '', $ie);
        }
        $this->inscricaoEstadual = $ie !== '' ? mb_strtoupper($ie) : '';

        // Reconfirma que a filial pertence à empresa atual antes de gravar — branchId
        // é propriedade pública do componente, não dado validado por relacionamento.
        $branch = $this->branchId
            ? Branch::withoutGlobalScopes()->where('company_id', $company->id)->find($this->branchId)
            : null;

        if (! $branch) {
            $this->addError('branchId', 'Selecione uma filial antes de salvar a configuração fiscal.');

            return;
        }

        abort_unless(auth()->user()->canAccessBranch($company, $branch->id), 403);

        $config = CompanyFiscalConfig::where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->first() ?? new CompanyFiscalConfig(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $environment = FiscalNoteService::resolveEmissionEnvironment($this->emissionEnvironment ?: null);

        // CNPJ não tem tela própria de edição — só é gravável aqui enquanto a filial
        // ainda não foi registrada na Focus NFe; uma vez registrada, o campo fica
        // travado (disabled na view) para não divergir do que a Focus já reconhece
        // como emissor. Antes disso, digitar errado e corrigir não deve depender de suporte.
        // A trava vem do banco, nunca do indicador público enviado pelo navegador.
        if ($config->isIssuerLocked()) {
            $registeredCnpj = $config->issuer_cnpj ?: \App\Services\Fiscal\FiscalRecipient::normalizeDocument($branch->cnpj ?: ($company->owner_cpf_cnpj ?? ''));
            if (\App\Services\Fiscal\FiscalRecipient::normalizeDocument($this->branchCnpj) !== $registeredCnpj
                || ($branch->cnpj && \App\Services\Fiscal\FiscalRecipient::normalizeDocument($branch->cnpj) !== $registeredCnpj)) {
                $this->addError('branchCnpj', 'O CNPJ registrado não pode ser alterado. Contate o suporte para revisar o emitente.');

                return;
            }
        } elseif ($this->branchCnpj !== '') {
            $digits = \App\Services\Fiscal\FiscalRecipient::normalizeDocument($this->branchCnpj);

            // Emitente com CNPJ alfanumérico depende de homologação com o provedor (chave de
            // acesso, cadastro na Focus, DANFE): recusado com aviso em vez de ser gravado truncado.
            if (preg_match('/[A-Z]/', $digits)) {
                $this->addError('branchCnpj', 'CNPJ alfanumérico de emitente ainda não é suportado na emissão. Fale com o suporte.');

                return;
            }

            if (strlen($digits) !== 14) {
                $this->addError('branchCnpj', 'CNPJ deve ter 14 dígitos.');

                return;
            }

            if (! \App\Helpers\Validation::isValidCnpj($digits)) {
                $this->addError('branchCnpj', 'CNPJ inválido. Confira os dígitos.');

                return;
            }

            // Só persiste depois de validar e confirmar o cadastro no provedor.
            $branch->cnpj = $digits;
            $this->branchCnpj = $digits;
        }

        // Com filial única, essa config é sempre a padrão da empresa (sem exigir
        // ação manual — cobre o caso majoritário hoje). Com múltiplas filiais, o
        // usuário escolhe via toggle; não é permitido desmarcar a única default
        // existente sem antes marcar outra, para manter uma filial inicial definida.
        // NFC-e em produção exige CSC + ID do Token gerados na SEFAZ: sem eles a Focus aceita
        // o cadastro, mas rejeita toda nota ("Código CSC não configurado"). Raw original pra
        // checar o CSC salvo sem decifrar (config antiga cifrada com outra APP_KEY quebra).
        if ($this->enabled && $environment === 'producao') {
            $missingCsc = $this->cscNfceProducao === '' && blank($config->getRawOriginal('csc_nfce_producao'));
            $missingIdToken = trim($this->idTokenNfceProducao) === '';

            if ($missingCsc) {
                $this->addError('cscNfceProducao', 'Informe o CSC de produção (gerado no portal da SEFAZ) para emitir NFC-e em produção.');
            }

            if ($missingIdToken) {
                $this->addError('idTokenNfceProducao', 'Informe o ID do Token CSC para emitir NFC-e em produção.');
            }

            if ($missingCsc || $missingIdToken) {
                return;
            }
        }

        $requestedDefault = Branch::withoutGlobalScopes()->where('company_id', $company->id)->count() > 1 ? $this->isDefault : true;
        $wasDefault = $config->exists && $config->is_default;

        if (! $requestedDefault && $wasDefault) {
            $hasOtherDefault = CompanyFiscalConfig::where('company_id', $company->id)
                ->where('id', '!=', $config->id)
                ->where('is_default', true)
                ->exists();

            if (! $hasOtherDefault) {
                $this->addError('isDefault', 'Marque outra filial como padrão antes de desmarcar esta.');

                return;
            }
        }

        $config->crt = $this->crt;
        $config->enabled = $this->enabled;
        $config->inscricao_estadual = $this->inscricaoEstadual ?: null;
        $config->inscricao_municipal = $this->inscricaoMunicipal ?: null;
        $config->provider = $this->provider;
        $config->environment = $environment;
        $config->emission_environment = $this->emissionEnvironment ?: null;
        $config->legal_name = trim($this->legalName);
        $config->issuer_cnpj = \App\Services\Fiscal\FiscalRecipient::normalizeDocument($branch->cnpj ?: ($company->owner_cpf_cnpj ?? '')) ?: null;
        $config->nfce_serie = (int) $this->nfceSerie;
        // NF-e sempre habilitada: CNPJ no destinatário sempre emite NF-e.
        $config->nfe_enabled = true;
        $config->nfe_serie = (int) $this->nfeSerie;
        $config->nfce_cnpj_enabled = $this->nfceCnpjEnabled;
        // Ligar marca o início: pedidos anteriores nunca saem sozinhos. Religar fecha o disjuntor.
        // Lê o valor gravado (não o atributo): config nova já nasce com o padrão ligado.
        $wasAutoIssueOn = $config->exists && (bool) $config->getOriginal('auto_issue_enabled');
        if ($this->autoIssueEnabled && ! $wasAutoIssueOn) {
            $config->auto_issue_enabled_at = now();
            $config->auto_issue_paused_at = null;
            $config->auto_issue_pause_reason = null;
            $config->auto_issue_resumed_at = null;
        }
        $config->auto_issue_enabled = $this->autoIssueEnabled;
        $config->id_token_nfce_producao = $this->idTokenNfceProducao ?: null;

        // Token/senha/CSC só são sobrescritos quando o usuário digita um novo valor —
        // o campo fica em branco no formulário para não expor o segredo já salvo.
        if ($this->providerToken !== '') {
            $config->provider_token = $this->providerToken;
        }

        if ($this->certificatePassword !== '') {
            $config->certificate_password = $this->certificatePassword;
        }

        if ($this->cscNfceProducao !== '') {
            $config->csc_nfce_producao = $this->cscNfceProducao;
        }

        // Habilitar o módulo exige registrar (ou atualizar) o CNPJ emissor na Focus NFe
        // (POST/PUT /v2/empresas) antes de qualquer coisa ser persistida localmente —
        // do contrário a filial fica "habilitada" sem a Focus reconhecer o emissor,
        // e a emissão de nota real falha silenciosamente.
        if ($this->enabled) {
            $cnpj = $config->issuer_cnpj ?? '';

            if (strlen($cnpj) !== 14) {
                $this->addError('enabled', 'Cadastre o CNPJ da filial (ou da empresa) antes de habilitar a emissão fiscal.');

                return;
            }

            // Emissão só vale com certificado A1 da filial: sem ele a emissão automática
            // (e qualquer nota) falha na SEFAZ. Exigido ao habilitar (transição), antes de
            // registrar na Focus NFe; configuração já habilitada segue salvando como antes.
            $wasEnabled = $config->exists && (bool) $config->getOriginal('enabled');
            if (! $wasEnabled && ! $this->certificateFile && blank($config->certificate_path)) {
                $this->addError('certificateFile', 'Envie o certificado A1 da filial antes de habilitar a emissão fiscal.');

                return;
            }

            try {
                $this->registerWithFocusNfe($company, $config, $cnpj, $branch);
            } catch (FocusNfeCompanyRegistrationException $e) {
                $this->mapFocusErrorsToForm($company, $e);

                return;
            } catch (ConnectionException|\Throwable $e) {
                Log::channel('fiscal')->error('Focus NFe: falha ao registrar empresa', [
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'error' => $e->getMessage(),
                ]);

                $this->addError('enabled', 'Não foi possível confirmar o cadastro com a Focus NFe agora. Tente novamente em instantes.');

                return;
            }
        }

        if ($this->certificateFile) {
            if ($config->certificate_path) {
                Storage::disk('local')->delete($config->certificate_path);
            }

            // Nome do arquivo inclui a filial — cada uma tem certificado próprio,
            // sem isso o certificado de uma filial sobrescreveria o de outra.
            $config->certificate_path = $this->certificateFile->storeAs(
                'fiscal-certificates',
                "company-{$company->id}-branch-{$branch->id}.".$this->certificateFile->getClientOriginalExtension(),
                'local',
            );
        }

        $config->is_default = $requestedDefault;

        DB::transaction(function () use ($company, $branch, $config, $requestedDefault) {
            $branch->save();
            if ($requestedDefault) {
                CompanyFiscalConfig::where('company_id', $company->id)
                    ->where('id', '!=', $config->id)
                    ->update(['is_default' => false]);
            }

            $config->save();
        });

        $this->certificateFile = null;
        $this->certificatePassword = '';
        $this->providerToken = '';
        $this->cscNfceProducao = '';
        $this->hasProviderToken = filled($config->provider_token);
        $this->hasCertificate = filled($config->certificate_path);
        $this->hasCscNfceProducao = filled($config->csc_nfce_producao);
        $this->focusNfeCompanyId = $config->focus_nfe_company_id;
        $this->hasBranchCnpj = $config->isIssuerLocked();
        $this->isDefault = $config->is_default;
        $this->fillAutoIssueState($config);

        session()->flash('status', 'Configurações fiscais salvas.');
        $this->returnToSetup($this->branchId);
    }

    /** Fecha o disjuntor da emissão automática depois de corrigir o motivo das rejeições. */
    public function resumeAutoIssue(): void
    {
        $company = app('current.company');
        abort_unless($company->fiscal_notes_enabled && auth()->user()->hasPermission('fiscal.settings', $company), 403);
        abort_unless(auth()->user()->canAccessBranch($company, $this->branchId), 403);

        $config = CompanyFiscalConfig::where('company_id', $company->id)->where('branch_id', $this->branchId)->first();
        if (! $config) {
            return;
        }

        $config->update(['auto_issue_paused_at' => null, 'auto_issue_pause_reason' => null, 'auto_issue_resumed_at' => now()]);
        $this->fillAutoIssueState($config);

        Log::channel('fiscal')->info('Emissão automática retomada', [
            'company_id' => $company->id,
            'fiscal_config_id' => $config->id,
            'user_id' => auth()->id(),
        ]);

        session()->flash('status', 'Emissão automática retomada nesta filial.');
        $this->returnToSetup($this->branchId);
    }

    private function fillAutoIssueState(?CompanyFiscalConfig $config): void
    {
        // Filial sem configuração salva nasce ligada; configuração existente mantém o que foi gravado.
        $this->autoIssueEnabled = $config ? (bool) $config->auto_issue_enabled : true;
        $this->autoIssuePausedAt = $config?->auto_issue_paused_at?->format('d/m/Y H:i');
        $this->autoIssuePauseReason = $config?->auto_issue_pause_reason;
    }

    private function registerWithFocusNfe(Company $company, CompanyFiscalConfig $config, string $cnpj, ?Branch $branch): void
    {
        // Filial criada no onboarding nasce sem endereço (preenchimento é feito depois
        // em /admin/filiais) — sem isso a Focus rejeita com "Município inválido:  -",
        // mensagem que não indica ao usuário o que corrigir. Valida antes de enviar.
        // Também cobre o caso de nenhuma filial selecionada (branchId inválido).
        if (! $branch?->address || ! $branch?->city || ! $branch?->state) {
            throw new FocusNfeCompanyRegistrationException(
                message: 'Cadastre o endereço completo da filial (endereço, cidade e UF) antes de habilitar a emissão fiscal.',
                statusCode: 422,
                errors: [],
                rawResponse: [],
            );
        }

        $payload = [
            'nome' => $config->legal_name,
            'cnpj' => $cnpj,
            'inscricao_estadual' => $this->inscricaoEstadual !== '' ? $this->inscricaoEstadual : 'ISENTO',
            'inscricao_municipal' => $this->inscricaoMunicipal ?: null,
            'regime_tributario' => $this->crt,
            'logradouro' => $branch?->address,
            'numero' => $branch?->number,
            'complemento' => $branch?->complement,
            'bairro' => $branch?->neighborhood,
            'municipio' => $branch?->city,
            'uf' => $branch?->state,
            'cep' => preg_replace('/\D/', '', $branch?->cep ?? '') ?: null,
            'habilita_nfce' => true,
            'habilita_nfe' => true,
            // A Focus numera a nota pela série do cadastro da empresa e ignora o 'serie' do
            // payload de emissão (só vale junto com 'numero'). Sem isso a série da tela não
            // tem efeito e a empresa emite sempre na série 1 — recadastrada (contador zerado),
            // bate em números já autorizados na SEFAZ: rejeição 539, duplicidade.
            'serie_nfce_producao' => (int) $this->nfceSerie,
            'serie_nfce_homologacao' => (int) $this->nfceSerie,
            'serie_nfe_producao' => (int) $this->nfeSerie,
            'serie_nfe_homologacao' => (int) $this->nfeSerie,
            'email' => $company->email,
            'telefone' => $branch?->phone,
        ];

        if ($this->certificateFile) {
            $certificateContent = file_get_contents($this->certificateFile->getRealPath());
            $password = $this->certificatePassword !== '' ? $this->certificatePassword : $config->certificate_password;

            // Valida arquivo+senha localmente (ext-openssl) antes de ir pra Focus —
            // sem isso o erro só aparece depois do round-trip com a API deles.
            if (! $this->certificatePasswordMatches($certificateContent, (string) $password)) {
                throw new FocusNfeCompanyRegistrationException(
                    message: 'Não foi possível ler o certificado com a senha informada. Verifique o arquivo (.pfx/.p12) e a senha.',
                    statusCode: 422,
                    errors: [],
                    rawResponse: [],
                );
            }

            $payload['arquivo_certificado_base64'] = base64_encode($certificateContent);
            $payload['senha_certificado'] = $password;
        }

        $csc = $this->cscNfceProducao !== '' ? $this->cscNfceProducao : $config->csc_nfce_producao;

        if ($csc) {
            $payload['csc_nfce_producao'] = $csc;
        }

        if ($this->idTokenNfceProducao !== '') {
            $payload['id_token_nfce_producao'] = $this->idTokenNfceProducao;
        }

        // Registro é feito pela conta integradora da plataforma na Focus NFe
        // (o token por filial só existe depois do registro, para emissão de nota).
        $service = new FocusNfeService(
            config('fiscal.focus_nfe.token'),
            $this->baseUrlForRegistration(),
        );

        try {
            $response = $config->focus_nfe_company_id
                ? $service->updateCompany($config->focus_nfe_company_id, $payload)
                : $service->createCompany($payload);
        } catch (FocusNfeCompanyRegistrationException $e) {
            // Empresa removida do lado da Focus (ou cadastrada em outra conta): o id salvo
            // aponta pro nada e todo PUT dá 404 — sem isso a filial nunca mais consegue
            // se registrar pela tela. Recadastra e troca id/tokens pelos novos.
            if ($e->statusCode !== 404 || ! $config->focus_nfe_company_id) {
                throw $e;
            }

            Log::channel('fiscal')->warning('Focus NFe: empresa não encontrada no PUT, recadastrando', [
                'company_id' => $company->id,
                'focus_nfe_company_id' => $config->focus_nfe_company_id,
            ]);

            $config->focus_nfe_company_id = null;
            $config->focus_nfe_webhook_id = null;
            $response = $service->createCompany($payload);
        }

        $config->focus_nfe_company_id = $response['id'] ?? $config->focus_nfe_company_id;
        $config->token_producao = $response['token_producao'] ?? $config->token_producao;
        $config->token_homologacao = $response['token_homologacao'] ?? $config->token_homologacao;
        $config->focus_nfe_registered_at = now();

        $this->ensureWebhookRegistered($cnpj, $config, $service, $company);
    }

    /**
     * Registra o webhook de status assíncrono (POST /v2/hooks) pro CNPJ da filial,
     * pra Focus NFe avisar autorização/rejeição de NFC-e no FiscalWebhookController
     * em vez de depender só de query() manual.
     *
     * Best-effort: não bloqueia o cadastro da filial (já feito acima) se falhar —
     * sem webhook o sistema ainda funciona via consulta manual, só perde a
     * atualização automática de status.
     */
    private function ensureWebhookRegistered(string $cnpj, CompanyFiscalConfig $config, FocusNfeService $service, Company $company): void
    {
        if ($config->focus_nfe_webhook_id) {
            return;
        }

        // Focus não consegue chamar uma URL local — local/testing não tem APP_URL
        // pública, então o registro só ficaria tentando e falhando à toa.
        if (app()->environment(['local', 'testing'])) {
            Log::channel('fiscal')->debug('Focus NFe: registro de webhook pulado (ambiente local/testing)', [
                'company_id' => $company->id,
            ]);

            return;
        }

        try {
            // Focus NFe não tem evento "nfce" isolado — autorização de NFC-e (modelo 65)
            // e NF-e (modelo 55) compartilham o evento "nfe". "nfce_contingencia" é caso
            // à parte (emissão em contingência), não cobre autorização normal.
            $existing = collect($service->listWebhooks())
                ->first(fn (array $hook) => ($hook['cnpj'] ?? null) === $cnpj && ($hook['event'] ?? null) === 'nfe');

            if ($existing) {
                // Webhook já existe na Focus com um segredo que não temos como recuperar
                // (a API não retorna o valor de authorization) — não sobrescreve
                // webhook_token local pra não dessincronizar do que a Focus vai enviar.
                $config->focus_nfe_webhook_id = $existing['id'] ?? null;

                return;
            }

            if (! $config->webhook_token) {
                $config->webhook_token = Str::random(40);
            }

            $response = $service->createWebhook([
                'event' => 'nfe',
                'url' => route('webhook.fiscal', absolute: true),
                'cnpj' => $cnpj,
                'authorization_header' => 'x-focus-nfe-token',
                'authorization' => $config->webhook_token,
            ]);

            $config->focus_nfe_webhook_id = $response['id'] ?? null;
        } catch (\Throwable $e) {
            Log::channel('fiscal')->warning('Focus NFe: falha ao registrar webhook', [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Muitos A1 brasileiros usam criptografia legada (pbeWithSHA1And40BitRC2-CBC), que o
     * OpenSSL 3 do PHP não abre ("digital envelope routines::unsupported") mesmo com a senha
     * certa. A verificação do MAC do PKCS12 roda antes da decifragem, então senha errada (ou
     * arquivo corrompido) sempre aparece como "mac verify failure" — só isso barra aqui; o
     * certificado legado com senha certa segue e a Focus NFe valida do lado dela.
     */
    private function certificatePasswordMatches(string $content, string $password): bool
    {
        while (openssl_error_string() !== false) {
            // descarta erros de chamadas anteriores
        }

        if (openssl_pkcs12_read($content, $parsed, $password)) {
            return true;
        }

        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        $legacyOnly = $errors !== []
            && collect($errors)->every(fn (string $e) => str_contains($e, 'unsupported') || str_contains($e, 'digital envelope'));

        if ($legacyOnly) {
            Log::channel('fiscal')->info('Focus NFe: certificado com criptografia legada, validação delegada à Focus', [
                'company_id' => app('current.company')->id,
            ]);
        }

        return $legacyOnly;
    }

    private function baseUrlForRegistration(): string
    {
        // /v2/empresas é gestão de conta (cadastro do CNPJ emissor), não emissão de nota —
        // só existe no domínio de produção da Focus NFe, mesmo pra registrar uma empresa
        // que vai emitir em homologação. Retorna 404 se chamado em homologacao.focusnfe.com.br.
        return config('fiscal.focus_nfe.base_url_producao');
    }

    private function mapFocusErrorsToForm(Company $company, FocusNfeCompanyRegistrationException $e): void
    {
        $message = $e->getMessage();
        $lower = mb_strtolower($message);

        if (str_contains($lower, 'senha') || str_contains($lower, 'certificado')) {
            $this->addError('certificateFile', $message);
        } else {
            $this->addError('enabled', $message);
        }

        Log::channel('fiscal')->warning('Focus NFe: erro ao registrar empresa', [
            'company_id' => $company->id,
            'status_code' => $e->statusCode,
            'message' => $message,
            'errors' => $e->errors,
            'raw_response' => $e->rawResponse,
        ]);
    }

    public function render()
    {
        return view('livewire.admin.fiscal.config')
            ->layout('layouts.app', ['title' => 'Dados fiscais']);
    }
}
