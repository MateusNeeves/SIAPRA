<?php

namespace App\Services;

/**
 * Resultado interno de uma solicitação de recuperação de senha.
 *
 * Nunca é exposto em produção: a resposta pública permanece genérica.
 * MAIL_ACCEPTED significa apenas que o transporte aceitou a mensagem,
 * não que ela foi entregue ao destinatário.
 */
enum CodigoRecuperacao: string
{
    case MAIL_ACCEPTED = 'MAIL_ACCEPTED';
    case USER_NOT_FOUND = 'USER_NOT_FOUND';
    case EMAIL_NOT_CONFIGURED = 'EMAIL_NOT_CONFIGURED';
    case INVALID_EMAIL = 'INVALID_EMAIL';
    case EMAIL_BLOCKED = 'EMAIL_BLOCKED';
    case RATE_LIMITED = 'RATE_LIMITED';
    case TRANSPORT_UNAVAILABLE = 'TRANSPORT_UNAVAILABLE';
    case PERSISTENCE_FAILED = 'PERSISTENCE_FAILED';
    case AUDIT_FAILED = 'AUDIT_FAILED';
    case MAIL_FAILED = 'MAIL_FAILED';
    case INTERNAL_ERROR = 'INTERNAL_ERROR';

    /** Mensagem exibida somente no diagnóstico local (APP_ENV=local e RECUPERACAO_DEBUG=true). */
    public function mensagemLocal(): string
    {
        return match ($this) {
            self::MAIL_ACCEPTED => 'Solicitação processada. O e-mail de recuperação foi aceito pelo servidor de e-mail (aceitação não garante entrega).',
            self::USER_NOT_FOUND => 'Nenhum usuário correspondente ao login informado foi encontrado.',
            self::EMAIL_NOT_CONFIGURED => 'O usuário não possui e-mail cadastrado.',
            self::INVALID_EMAIL => 'O e-mail cadastrado para o usuário não é válido.',
            self::EMAIL_BLOCKED => 'O e-mail cadastrado para o usuário está bloqueado para recuperação.',
            self::RATE_LIMITED => 'Solicitação não processada: limite de tentativas atingido ou limitador indisponível.',
            self::TRANSPORT_UNAVAILABLE => 'O transporte de e-mail configurado não é permitido para recuperação.',
            self::PERSISTENCE_FAILED => 'Não foi possível registrar a recuperação no banco de dados.',
            self::AUDIT_FAILED => 'Não foi possível registrar a auditoria da recuperação.',
            self::MAIL_FAILED => 'Não foi possível enviar o e-mail de recuperação. Consulte os logs da aplicação.',
            self::INTERNAL_ERROR => 'Erro interno ao processar a recuperação. Consulte os logs da aplicação.',
        };
    }

    public function sucesso(): bool
    {
        return $this === self::MAIL_ACCEPTED;
    }
}
