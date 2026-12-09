<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

class AffiliateDocumentScanner
{
    public function scan(UploadedFile $file, string $field): void
    {
        $binary = config('services.hospeda.affiliate_document_scanner');
        if (! is_string($binary) || ! str_starts_with($binary, '/') || ! is_executable($binary)) {
            throw new ServiceUnavailableHttpException(null, 'A verificação de documentos está indisponível. Tente novamente mais tarde.');
        }

        try {
            $scanner = new Process([$binary, '--fdpass', '--no-summary', '--', $file->getPathname()]);
            $scanner->setTimeout(12);
            $scanner->disableOutput();
            $exitCode = $scanner->run();
        } catch (RuntimeException) {
            throw new ServiceUnavailableHttpException(null, 'A verificação de documentos está indisponível. Tente novamente mais tarde.');
        }

        if ($exitCode === 1) {
            throw ValidationException::withMessages([$field => 'A verificação de segurança recusou esta imagem. Envie outra.']);
        }

        if ($exitCode !== 0) {
            throw new ServiceUnavailableHttpException(null, 'A verificação de documentos está indisponível. Tente novamente mais tarde.');
        }
    }
}
