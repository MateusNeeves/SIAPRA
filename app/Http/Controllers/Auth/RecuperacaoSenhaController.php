<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\CodigoRecuperacao;
use App\Services\LimitesRecuperacao;
use App\Services\RecuperacaoSenhaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RecuperacaoSenhaController extends Controller
{
    public const MESSAGE = 'Se o login estiver cadastrado e possuir um e-mail válido, você receberá as instruções de recuperação.';

    public function create()
    {
        return view('auth.esqueci-senha');
    }

    public function store(Request $request, RecuperacaoSenhaService $service)
    {
        $request->validate(['username' => ['required', 'string', 'max:255']]);
        $correlationId = (string) Str::uuid();
        $code = app(Timebox::class)->call(function () use ($request, $service, $correlationId) {
            $allowed = app(LimitesRecuperacao::class)->admit(
                $request->input('username'), $request->ip());
            if (! $allowed) {
                Log::notice('recovery.rate_limited', ['recovery_id' => $correlationId, 'code' => CodigoRecuperacao::RATE_LIMITED->value]);

                return CodigoRecuperacao::RATE_LIMITED;
            }

            return $service->issue($request->input('username'), $correlationId);
        }, max(0, config('recuperacao.floor_ms')) * 1000);

        // The public response is identical for every outcome (anti-enumeration).
        if (! self::diagnosticsEnabled()) {
            return back()->with('status', self::MESSAGE);
        }

        return back()->withInput($request->only('username'))->with('recuperacao_diagnostico', [
            'sucesso' => $code->sucesso(),
            'mensagem' => $code->mensagemLocal(),
            'codigo' => $code->value,
            'correlacao' => $correlationId,
        ]);
    }

    /** Detailed feedback only on a local environment with RECUPERACAO_DEBUG=true. */
    public static function diagnosticsEnabled(): bool
    {
        return app()->environment('local') && config('recuperacao.debug') === true;
    }

    public function edit(Request $request, RecuperacaoSenhaService $service)
    {
        abort_unless($service->valid($request->user(), $request->session()->get('recuperacao_senha')), 403);

        return view('auth.senha-obrigatoria');
    }

    public function update(Request $request, RecuperacaoSenhaService $service)
    {
        if (! $request->session()->exists('recuperacao_senha')) {
            return redirect()->route('dashboard');
        }
        $data = $request->validate(['password' => ['required', 'string', 'confirmed', 'min:8']]);
        try {
            $service->finish($request, $data['password']);
        } catch (ValidationException $e) {
            throw $e;
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 403) {
                throw $e;
            }
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['message' => 'Sessão expirada. Entre novamente.'], 401)
                : redirect()->route('login')->with('status', 'Sessão expirada. Entre novamente.');
        } catch (\Throwable $e) {
            logger()->error('Falha transacional na redefinição de senha.');

            return back()->withErrors(['password' => 'Não foi possível concluir. Tente novamente.']);
        }

        return redirect()->route('dashboard')->with('status', 'Senha redefinida com sucesso.');
    }
}
