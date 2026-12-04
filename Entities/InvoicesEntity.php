<?php

namespace Okay\Modules\Sviat\Monobank\Entities;

use Okay\Core\Entity\Entity;

/**
 * Рахунки Monobank, створені для замовлень, і позначка, що оплату за рахунком уже проведено.
 * Рахунок, створений до появи таблиці, з'являється тут лише в момент оплати (claimPayment()).
 */
class InvoicesEntity extends Entity
{
    protected static $fields = [
        'id',
        'order_id',
        'invoice_id',
        'page_url',
        'amount',
        'created',
        'paid',
    ];

    protected static $defaultOrderFields = ['id DESC'];
    protected static $table = 'sviat__monobank__invoices';
    protected static $tableAlias = 'smi';

    public function record(int $orderId, string $invoiceId, string $pageUrl, int $amount): void
    {
        $this->add([
            'order_id'   => $orderId,
            'invoice_id' => $invoiceId,
            'page_url'   => $pageUrl,
            'amount'     => $amount,
            'created'    => date('Y-m-d H:i:s'),
            'paid'       => 0,
        ]);
    }

    /** @return list<object> рахунки замовлення, створені не раніше $since, від найновішого */
    public function recentForOrder(int $orderId, int $since): array
    {
        $recent = [];
        foreach ($this->find(['order_id' => $orderId, 'limit' => 20]) as $invoice) {
            if (strtotime((string) $invoice->created) >= $since) {
                $recent[] = $invoice;
            }
        }

        return $recent;
    }

    /**
     * Позначає рахунок проведеним. true отримує рівно один виклик на рахунок: вебхук і перевірка
     * стану з повторного «Оплатити» можуть прийти одночасно, і побічні дії оплати (листи,
     * списання залишків) мусить виконати лише один із них. Атомарність дає сама база:
     * UPDATE … WHERE paid = 0 і INSERT IGNORE за унікальним invoice_id.
     */
    public function claimPayment(int $orderId, string $invoiceId, int $amount): bool
    {
        $update = $this->queryFactory->newUpdate();
        $update->table(self::getTable())
            ->set('paid', 1)
            ->where('invoice_id = :invoice_id')
            ->where('paid = 0')
            ->bindValue('invoice_id', $invoiceId);
        if ($this->db->query($update) && (int) $this->db->affectedRows() === 1) {
            return true;
        }

        // Рядка немає: рахунок створено до появи таблиці. Якщо рядок уже є з paid = 1, IGNORE нічого не вставить.
        $insert = $this->queryFactory->newInsert();
        $insert->into(self::getTable())
            ->cols(['order_id', 'invoice_id', 'page_url', 'amount', 'created', 'paid'])
            ->bindValues([
                'order_id'   => $orderId,
                'invoice_id' => $invoiceId,
                'page_url'   => '',
                'amount'     => $amount,
                'created'    => date('Y-m-d H:i:s'),
                'paid'       => 1,
            ])
            ->ignore();

        return $this->db->query($insert) && (int) $this->db->affectedRows() === 1;
    }
}
