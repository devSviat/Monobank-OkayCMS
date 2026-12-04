<?php

namespace Okay\Modules\Sviat\Monobank\Payment;

use Okay\Core\EntityFactory;
use Okay\Modules\Sviat\Monobank\Api\MonobankClient;
use Okay\Modules\Sviat\Monobank\Entities\InvoicesEntity;

/**
 * Повторне «Оплатити» веде на вже створений рахунок замість нового: два робочі рахунки
 * одного замовлення — це шлях до двох оплат. Оплачений рахунок модуль ніколи не скасовує.
 */
class InvoiceReuse
{
    public const int VALIDITY = 86400;

    /** Межа запитів стану до Monobank на одне натискання. */
    private const int MAX_CHECKED = 3;

    public function __construct(
        private MonobankClient $client,
        private EntityFactory $entityFactory,
        private PaymentProcessor $paymentProcessor
    ) {
    }

    /**
     * @return string|null адреса сторінки оплати наявного рахунку; '' — повернути покупця на сторінку
     *                     замовлення (оплата вже йде або щойно зарахована); null — потрібен новий рахунок
     */
    public function find(int $orderId, string $token, int $amountMinor): ?string
    {
        /** @var InvoicesEntity $invoices */
        $invoices = $this->entityFactory->get(InvoicesEntity::class);

        $checked = 0;
        foreach ($invoices->recentForOrder($orderId, time() - self::VALIDITY) as $invoice) {
            if ((int) $invoice->paid === 1) {
                continue;
            }
            if ($checked++ >= self::MAX_CHECKED) {
                break;
            }

            $status = $this->client->getInvoiceStatus($token, (string) $invoice->invoice_id);
            if ($status === null) {
                // Без відповіді Monobank поводимося як до появи цієї перевірки: оплату не блокуємо.
                return null;
            }

            $state = strtolower((string) ($status['status'] ?? ''));
            if ($state === InvoiceStatus::CREATED) {
                if ((int) $invoice->amount === $amountMinor && (string) $invoice->page_url !== '') {
                    return (string) $invoice->page_url;
                }
                // Сума замовлення змінилась. Monobank щойно підтвердив, що за рахунком не платили,
                // а remove скасовує лише неоплачений рахунок.
                $this->client->removeInvoice($token, (string) $invoice->invoice_id);
                continue;
            }
            if ($state === InvoiceStatus::PROCESSING) {
                return '';
            }
            if (InvoiceStatus::isPaid($state)) {
                // Оплата пройшла, а вебхук ще не дійшов: зараховуємо її так само, як із вебхука.
                $this->paymentProcessor->apply($status);
                return '';
            }
        }

        return null;
    }
}
