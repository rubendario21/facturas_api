<?php

declare(strict_types=1);

namespace App\Domain\Receipts;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;

/**
 * Lee el comprobante con Claude (visión) y devuelve el valor transferido.
 * Si no hay clave configurada o el servicio falla, el pago queda para revisión
 * manual (status "error"), nunca se aprueba solo.
 */
final class ClaudeReceiptReader implements ReceiptReader
{
    private const PROMPT = <<<'TXT'
        Este archivo debería ser un comprobante de una transferencia o pago en Colombia (Nequi, Daviplata,
        Bancolombia, Bre-B / llave u otro banco). Extrae el valor transferido.

        - En Colombia el punto separa miles y la coma los decimales: "$ 50.000" son cincuenta mil pesos y
          "$ 49.900,50" son cuarenta y nueve mil novecientos con cincuenta centavos. Devuelve el número sin
          formato (50000 o 49900.5).
        - Usa el valor de la transferencia, no saldos, costos de la transacción ni otros números.
        - Si no es un comprobante de pago o no se puede leer el valor con seguridad, marca
          is_payment_receipt o amount_found en false y explica el motivo en notes.
        - destination: la llave, celular o cuenta de destino si aparece; reference: el número de
          comprobante o referencia si aparece; date: la fecha del pago tal como aparece.
        TXT;

    public function __construct(private readonly string $apiKey, private readonly string $model)
    {
    }

    public function read(string $path, string $mime, float $expected): array
    {
        if ($this->apiKey === '') {
            return ['status' => 'error', 'amount' => null,
                'detail' => 'La lectura automática no está configurada (falta ANTHROPIC_API_KEY). Revisa el valor a mano.'];
        }
        $data = base64_encode((string) file_get_contents($path));
        $file = $mime === 'application/pdf'
            ? ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $data]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $data]];

        try {
            $message = (new Client(apiKey: $this->apiKey))->messages->create(
                model: $this->model,
                maxTokens: 2000,
                messages: [['role' => 'user', 'content' => [$file, ['type' => 'text', 'text' => self::PROMPT]]]],
                outputConfig: [
                    'effort' => 'low',
                    'format' => [
                        'type' => 'json_schema',
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'is_payment_receipt' => ['type' => 'boolean'],
                                'amount_found' => ['type' => 'boolean'],
                                'amount' => ['type' => ['number', 'null']],
                                'destination' => ['type' => ['string', 'null']],
                                'reference' => ['type' => ['string', 'null']],
                                'date' => ['type' => ['string', 'null']],
                                'notes' => ['type' => 'string'],
                            ],
                            'required' => ['is_payment_receipt', 'amount_found', 'amount', 'destination', 'reference', 'date', 'notes'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
            );
        } catch (AuthenticationException) {
            return self::error('La clave de Anthropic no es válida.');
        } catch (RateLimitException) {
            return self::error('El servicio de lectura está saturado.');
        } catch (APIStatusException $e) {
            report($e);
            return self::error('El servicio de lectura respondió con un error.');
        } catch (APIConnectionException $e) {
            report($e);
            return self::error('No se pudo conectar con el servicio de lectura.');
        }

        if ($message->stopReason === 'refusal') {
            return ['status' => 'unreadable', 'amount' => null, 'detail' => 'No se pudo analizar el archivo. Revísalo a mano.'];
        }
        $result = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $result = json_decode($block->text, true);
                break;
            }
        }
        if (!is_array($result)) {
            return self::error('La respuesta del servicio de lectura no fue válida.');
        }
        $extra = array_filter([
            $result['destination'] ? 'Destino: ' . $result['destination'] : null,
            $result['reference'] ? 'Ref.: ' . $result['reference'] : null,
            $result['date'] ? 'Fecha: ' . $result['date'] : null,
        ]);
        $detail = trim(implode(' · ', $extra) . ($result['notes'] !== '' ? ' — ' . $result['notes'] : ''), ' —');
        if (!$result['is_payment_receipt'] || !$result['amount_found'] || !is_numeric($result['amount'])) {
            return ['status' => 'unreadable', 'amount' => null, 'detail' => $detail ?: 'No se encontró el valor.'];
        }
        $amount = round((float) $result['amount'], 2);
        return [
            'status' => ReceiptCompare::matches($amount, $expected) ? 'match' : 'mismatch',
            'amount' => $amount,
            'detail' => $detail,
        ];
    }

    private static function error(string $why): array
    {
        return ['status' => 'error', 'amount' => null, 'detail' => $why . ' Revisa el valor a mano.'];
    }
}
