<?php

namespace App\Console\Commands;

use App\Enums\DirectBookingOrderStatus;
use App\Models\DirectBookingOrder;
use App\Services\MoneyAmount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class NotifyLagoaSales extends Command
{
    protected $signature = 'lagoa:notify-sales';

    protected $description = 'Avisa os consultores sobre ingressos pagos por cartão ou Pix';

    public function handle(): int
    {
        if (config('services.lagoa_alerts.enabled') !== true) {
            return self::SUCCESS;
        }
        $key = config('services.lagoa_alerts.key');
        $group = config('services.lagoa_alerts.group');
        $since = config('services.lagoa_alerts.since');
        if (! is_string($key) || trim($key) === '' || ! is_string($group) || ! preg_match('/^[0-9]{10,24}@g\.us$/D', $group)
            || ! is_string($since) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $since)
            || ! strtotime($since)) {
            $this->error('Configuração de alertas Lagoa incompleta.');

            return self::FAILURE;
        }
        $orders = DirectBookingOrder::query()->where('gateway_provider', 'cielo')
            ->where('payment_status', 'approved')->where('paid_at', '>=', gmdate('Y-m-d H:i:s', strtotime($since)))
            ->whereNotNull('quote_snapshot->lagoa->date')
            ->whereNotIn('id', DB::table('lagoa_sale_alerts')->select('order_id'))
            ->select('id')->lazyById(50);
        $failed = false;
        foreach ($orders as $candidate) {
            $text = $this->claim($candidate->id);
            if ($text === null) {
                continue;
            }
            $id = null;
            try {
                $response = Http::withHeaders(['apikey' => $key])->withoutRedirecting()->connectTimeout(3)->timeout(10)
                    ->post('https://evo.caldasindica.com/message/sendText/solar-teste', [
                        'number' => $group, 'text' => $text, 'linkPreview' => false,
                    ]);
                if ($response->successful() && $response->json('key.fromMe') === true && $response->json('key.remoteJid') === $group) {
                    $id = $response->json('key.id');
                }
            } catch (Throwable) {
                // A timeout can occur after acceptance. Keep the claim for manual reconciliation.
            }
            $accepted = is_string($id) && trim($id) !== '' && strlen($id) <= 255;
            DB::table('lagoa_sale_alerts')->where('order_id', $candidate->id)->update([
                'status' => $accepted ? 'accepted' : 'review', 'message_id' => $accepted ? $id : null, 'updated_at' => now(),
            ]);
            if (! $accepted) {
                $failed = true;
                $this->error('Alerta Lagoa sem confirmação. Confira o grupo antes de reenviar.');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function claim(string $id): ?string
    {
        return DB::transaction(function () use ($id): ?string {
            $order = DirectBookingOrder::query()->lockForUpdate()->find($id);
            if (! $order || $order->payment_status !== 'approved' || $order->gateway_provider !== 'cielo'
                || ! in_array($order->status, [DirectBookingOrderStatus::PagoEmConfirmacao, DirectBookingOrderStatus::Confirmado], true)
                || $order->currency !== 'BRL' || $order->payment_currency !== 'BRL' || ! $order->paid_at || $order->paid_at->isFuture()
                || DB::table('lagoa_sale_alerts')->where('order_id', $id)->exists()) {
                return null;
            }
            $attempts = $order->paymentAttempts()->where('status', 'approved')->lockForUpdate()->get();
            $attempt = $attempts->first();
            $ticket = $order->quote_snapshot['lagoa'] ?? [];
            $date = $ticket['date'] ?? null;
            $qty = $ticket['quantity'] ?? null;
            $unit = $ticket['unitPriceCents'] ?? null;
            $base = MoneyAmount::toCents($order->quote_total);
            $captured = $attempt?->gateway_provider === 'cielo' && $attempt->gateway_status === 'captured';
            $pixPaid = $attempt?->gateway_provider === 'mercadopago_qr_orders' && $attempt->payment_method === 'pix'
                && $attempt->gateway_order_id && $attempt->gateway_status === 'approved';
            if ($attempts->count() !== 1 || (! $captured && ! $pixPaid)
                || ! $attempt->paid_at || $attempt->error_code !== null || ! $attempt->gateway_payment_id
                || $attempt->gateway_payment_id !== $order->gateway_payment_id || $attempt->currency !== 'BRL'
                || ! $base || MoneyAmount::toCents($attempt->base_amount ?? $attempt->amount) !== $base
                || MoneyAmount::toCents($attempt->amount) !== MoneyAmount::toCents($order->payment_amount)
                || MoneyAmount::toCents($attempt->amount) < $base
                || ! is_int($qty) || $qty < 1 || $qty > 300 || $unit !== 9000 || $base <= $qty * $unit
                || ! is_string($date) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
                || $date < $order->check_in->toDateString() || $date > $order->check_out->toDateString()) {
                return null;
            }
            DB::table('lagoa_sale_alerts')->insert(['order_id' => $id, 'status' => 'sending', 'created_at' => now(), 'updated_at' => now()]);
            $reference = preg_match('/^[A-Za-z0-9_-]{1,64}$/D', (string) $order->stays_reservation_id)
                ? $order->stays_reservation_id : strtoupper(substr($order->public_reference, 0, 12));
            $total = number_format($qty * $unit / 100, 2, ',', '.');

            return "🎟️ *Lagoa Termas Parque | Pagamento aprovado*\n\nReserva: {$reference}\nVisita: {$parts[3]}/{$parts[2]}/{$parts[1]}\nIngressos: {$qty}\nTotal dos ingressos: R$ {$total}\n\nConfira a emissão no TravelXS. Se não houver ingresso emitido, emita manualmente. Envie ao titular e registre o envio.";
        });
    }
}
