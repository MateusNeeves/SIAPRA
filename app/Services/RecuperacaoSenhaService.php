<?php

namespace App\Services;

use App\Mail\SenhaTemporaria;
use App\Models\Log as AuditLog;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\MailFake;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class RecuperacaoSenhaService
{
    public function generate(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $password = '';
        for ($i = 0; $i < 12; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }

    public function marker(User $user): array
    {
        $key = config('app.key');
        if (! $key) {
            throw new \RuntimeException('Chave de aplicação ausente.');
        }

        return ['user_id' => $user->id, 'binding' => hash_hmac('sha256', 'siapra-recovery:'.$user->temp_password, $key)];
    }

    public function valid(?User $user, mixed $marker): bool
    {
        return $user && $user->temp_password && $user->temp_password_expires_at?->isFuture()
            && is_array($marker) && ($marker['user_id'] ?? null) === $user->id
            && is_string($marker['binding'] ?? null)
            && hash_equals($this->marker($user)['binding'], $marker['binding']);
    }

    public function clear(User $user): void
    {
        $user->temp_password = null;
        $user->temp_password_expires_at = null;
    }

    public function audit(User $user, string $action): void
    {
        AuditLog::create(['id_user' => $user->id,
            'id_acao' => DB::table('acoes')->where('descricao', $action)->value('id'),
            'tipo' => 'Info', 'descricao' => $action, 'data_hora' => now()]);
    }

    public function assertTransport(): void
    {
        if ($this->usingFakeMailer()) {
            return;
        }
        // Reject logging, composite fallbacks and unknown custom transports.
        $transport = config('mail.mailers.'.config('mail.default').'.transport');
        if (! in_array($transport, ['smtp', 'ses', 'ses-v2', 'postmark', 'mailgun', 'sendmail'], true)) {
            throw new \RuntimeException('Transporte sensível indisponível.');
        }
    }

    public function issue(string $username, ?string $correlationId = null): CodigoRecuperacao
    {
        $context = ['recovery_id' => $correlationId ?? (string) Str::uuid()];
        $issued = null;
        $previous = null;
        $stage = 'transport';
        Log::info('recovery.request.received', $context);
        try {
            try {
                $this->assertTransport();
            } catch (\Throwable $e) {
                return $this->failed(CodigoRecuperacao::TRANSPORT_UNAVAILABLE, $stage, $e, $context
                    + ['mailer' => config('mail.default')]);
            }
            $plain = $this->generate();
            $hash = Hash::make($plain);
            $stage = 'user_lookup';
            $outcome = DB::transaction(function () use ($username, $hash, &$stage, &$previous, &$context) {
                $user = User::where('username', $username)->lockForUpdate()->first();
                if ($ineligible = $this->ineligibility($user)) {
                    return $ineligible;
                }
                $context['user_id'] = $user->id;
                Log::info('recovery.user.resolved', $context + ['email' => $this->maskEmail($user->email)]);
                $previous = ['hash' => $user->temp_password, 'expires' => $user->temp_password_expires_at];
                $stage = 'persist';
                $user->temp_password = $hash;
                $user->temp_password_expires_at = now()->addMinutes(max(1, config('recuperacao.minutes')));
                $user->save();
                $stage = 'audit';
                $this->audit($user, 'Recuperação emitida');

                return $user;
            });
            if ($outcome instanceof CodigoRecuperacao) {
                Log::info('recovery.user.ineligible', $context + ['code' => $outcome->value]);

                return $outcome;
            }
            $issued = $outcome;
            Log::info('recovery.temporary_password.persisted', $context
                + ['expires_at' => $issued->temp_password_expires_at->toIso8601String()]);
            Log::info('recovery.audit.recorded', $context);
            $stage = 'mail';
            $sent = Mail::to($issued->email)->send(new SenhaTemporaria($plain, $issued->temp_password_expires_at));
            if ($sent === null && ! $this->usingFakeMailer()) {
                // Laravel returns null when the message was not handed to the transport.
                throw new \RuntimeException('Mensagem não aceita pelo transporte.');
            }
            Log::info('recovery.mail.accepted', $context + [
                'mailer' => config('mail.default'),
                'message_id' => $sent?->getMessageId(),
            ]);

            return CodigoRecuperacao::MAIL_ACCEPTED;
        } catch (\Throwable $e) {
            $code = match ($stage) {
                'user_lookup', 'persist' => CodigoRecuperacao::PERSISTENCE_FAILED,
                'audit' => CodigoRecuperacao::AUDIT_FAILED,
                'mail' => CodigoRecuperacao::MAIL_FAILED,
                default => CodigoRecuperacao::INTERNAL_ERROR,
            };
            // Persistence and audit run in one transaction: on failure nothing was stored.
            // Only a committed but unsent credential needs compensation.
            if ($issued) {
                try {
                    $this->compensate($issued->id, $issued->temp_password, $previous['hash'] ?? null, $previous['expires'] ?? null);
                    Log::warning('recovery.compensated', $context);
                } catch (\Throwable $compensation) {
                    Log::error('recovery.compensation_failed', $context + $this->describe($compensation));
                }
            }

            return $this->failed($code, $stage, $e, $context);
        }
    }

    /** Eligibility rules, unchanged; only the reason is now distinguished. */
    private function ineligibility(?User $user): ?CodigoRecuperacao
    {
        return match (true) {
            ! $user => CodigoRecuperacao::USER_NOT_FOUND,
            $user->email === null || trim($user->email) === '' => CodigoRecuperacao::EMAIL_NOT_CONFIGURED,
            ! filter_var($user->email, FILTER_VALIDATE_EMAIL) => CodigoRecuperacao::INVALID_EMAIL,
            in_array(strtolower($user->email), config('recuperacao.blocked_emails'), true) => CodigoRecuperacao::EMAIL_BLOCKED,
            default => null,
        };
    }

    private function failed(CodigoRecuperacao $code, string $stage, \Throwable $e, array $context): CodigoRecuperacao
    {
        $level = $code === CodigoRecuperacao::TRANSPORT_UNAVAILABLE ? 'warning' : 'error';
        Log::log($level, 'recovery.failed', $context + ['code' => $code->value, 'stage' => $stage] + $this->describe($e));

        return $code;
    }

    /**
     * Sanitized exception details. Messages are never logged: they may carry SQL
     * bindings (password hashes), recipient addresses or SMTP credentials.
     */
    private function describe(\Throwable $e): array
    {
        $details = ['exception_class' => $e::class];
        if ($e instanceof QueryException) {
            $details['sqlstate'] = (string) $e->getCode();
        } elseif ($e instanceof TransportExceptionInterface && is_int($e->getCode()) && $e->getCode() !== 0) {
            $details['transport_code'] = $e->getCode();
        }
        if ($e->getPrevious()) {
            $details['previous_exception_class'] = $e->getPrevious()::class;
        }

        return $details;
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2) + [1 => ''];

        return mb_substr($local, 0, 1).'***@'.$domain;
    }

    private function usingFakeMailer(): bool
    {
        return app()->runningUnitTests() && Mail::getFacadeRoot() instanceof MailFake;
    }

    /**
     * Undo an emission whose e-mail was not accepted. A previous recovery that was
     * still valid is restored, unless it was itself never sent (concurrent failures).
     */
    public function compensate(int $id, string $hash, ?string $previousHash = null, ?CarbonInterface $previousExpires = null): void
    {
        DB::transaction(function () use ($id, $hash, $previousHash, $previousExpires) {
            $user = User::whereKey($id)->lockForUpdate()->first();
            $this->markUnsent($hash);
            if ($user && hash_equals($hash, $user->temp_password ?? '')) {
                $restore = $previousHash && $previousExpires?->isFuture() && $this->wasSent($previousHash);
                $user->temp_password = $restore ? $previousHash : null;
                $user->temp_password_expires_at = $restore ? $previousExpires : null;
                $user->save();
                $this->audit($user, 'Recuperação: falha de envio');
            }
        });
    }

    private function markUnsent(string $hash): void
    {
        try {
            Cache::put('recovery:unsent:'.hash('sha256', $hash), true, now()->addMinutes(max(1, config('recuperacao.minutes'))));
        } catch (\Throwable $e) {
            // wasSent() fails closed when the cache is unavailable.
        }
    }

    private function wasSent(string $hash): bool
    {
        try {
            return ! Cache::has('recovery:unsent:'.hash('sha256', $hash));
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function authenticate(Request $request): bool
    {
        return DB::transaction(function () use ($request) {
            // Serialize verification and cancellation against emissions/password changes.
            $user = User::where('username', $request->input('username'))->lockForUpdate()->first();
            if (Auth::guard('web')->attempt($request->only('username', 'password'), false)) {
                if ($user->temp_password) {
                    $this->clear($user);
                    $user->save();
                    $this->audit($user, 'Recuperação cancelada');
                }
                $request->session()->forget('recuperacao_senha');

                return true;
            }
            // Always perform the second hash check, even if absent or expired.
            $temporaryMatches = Hash::check($request->input('password'),
                $user?->temp_password ?? app(SenhaFicticia::class)->hash());
            if (! $user || ! $user->temp_password || ! $user->temp_password_expires_at?->isFuture()
                || ! $temporaryMatches) {
                return false;
            }
            $this->audit($user, 'Autenticação temporária');
            Auth::guard('web')->login($user, false);
            $request->session()->put('recuperacao_senha', $this->marker($user));

            return true;
        });
    }

    public function finish(Request $request, string $password): void
    {
        DB::transaction(function () use ($request, $password) {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->first();
            abort_unless($this->valid($user, $request->session()->get('recuperacao_senha')), 403);
            if (Hash::check($password, $user->temp_password)) {
                throw ValidationException::withMessages(['password' => 'Escolha uma senha diferente da temporária.']);
            }
            if (config('session.driver') !== 'database'
                || (config('session.connection') && config('session.connection') !== config('database.default'))) {
                throw ValidationException::withMessages(['password' => 'Redefinição indisponível. Contate o suporte.']);
            }
            $user->password = Hash::make($password);
            $user->remember_token = Str::random(60);
            $this->clear($user);
            $user->save();
            DB::table(config('session.table'))->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())->delete();
            $this->audit($user, 'Recuperação concluída');
            $request->user()->setRawAttributes($user->getAttributes(), true);
        });
        $request->session()->forget('recuperacao_senha');
        $request->session()->forget('url.intended');
        $request->session()->regenerate();
    }

    public function voluntary(Request $request): void
    {
        DB::transaction(function () use ($request) {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if (! Hash::check($request->input('current_password'), $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'Senha atual incorreta.']);
            }
            $user->password = $request->input('password');
            $this->clear($user);
            $user->save();
            $request->user()->setRawAttributes($user->getAttributes(), true);
        });
    }
}
