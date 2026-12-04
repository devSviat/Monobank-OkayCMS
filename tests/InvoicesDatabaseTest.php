<?php

namespace Modules\Sviat\Monobank;

use Aura\Sql\ExtendedPdo;
use Okay\Core\EntityFactory;
use Okay\Core\ServiceLocator;
use Okay\Modules\Sviat\Monobank\Entities\InvoicesEntity;
use PHPUnit\Framework\TestCase;

/**
 * claimPayment() на живій базі: «рівно один true на рахунок» тримають UPDATE … WHERE paid = 0
 * та INSERT IGNORE за унікальним ключем, і стаб їх не перевірить. Пропускається без бази
 * або без таблиці модуля; усе відкочується транзакцією.
 */
class InvoicesDatabaseTest extends TestCase
{
    private const int ORDER = 2_000_000_001;

    private ExtendedPdo $pdo;
    private InvoicesEntity $invoices;
    private bool $inTransaction = false;

    protected function setUp(): void
    {
        try {
            $this->pdo = ServiceLocator::getInstance()->getService(ExtendedPdo::class);
            $this->pdo->query('SELECT 1');
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази: ' . $e->getMessage());
        }

        $this->invoices = ServiceLocator::getInstance()->getService(EntityFactory::class)->get(InvoicesEntity::class);
        try {
            $this->pdo->query('SELECT 1 FROM ' . $this->table() . ' LIMIT 1');
        } catch (\PDOException) {
            $this->markTestSkipped('модуль Monobank не оновлено до 1.2.0');
        }

        $this->pdo->beginTransaction();
        $this->inTransaction = true;
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testRecordedInvoiceIsClaimedOnce(): void
    {
        $this->invoices->record(self::ORDER, 'test-inv-a', 'https://pay.example.test/a', 43000);

        self::assertTrue($this->invoices->claimPayment(self::ORDER, 'test-inv-a', 43000));
        self::assertFalse($this->invoices->claimPayment(self::ORDER, 'test-inv-a', 43000));
        self::assertSame(1, $this->rows('test-inv-a'));
    }

    public function testUnknownInvoiceIsClaimedOnce(): void
    {
        self::assertTrue($this->invoices->claimPayment(self::ORDER, 'test-inv-b', 43000));
        self::assertFalse($this->invoices->claimPayment(self::ORDER, 'test-inv-b', 43000));
        self::assertSame(1, $this->rows('test-inv-b'));
    }

    public function testRecentInvoicesNewestFirstWithinWindow(): void
    {
        $this->invoices->record(self::ORDER, 'test-inv-old', 'https://pay.example.test/old', 43000);
        $this->invoices->record(self::ORDER, 'test-inv-new', 'https://pay.example.test/new', 43000);
        $this->pdo->perform(
            'UPDATE ' . $this->table() . ' SET created = NOW() - INTERVAL 2 DAY WHERE invoice_id = :id',
            ['id' => 'test-inv-old']
        );

        $recent = $this->invoices->recentForOrder(self::ORDER, time() - 86400);

        self::assertSame(['test-inv-new'], array_map(fn ($i) => $i->invoice_id, $recent));
    }

    private function rows(string $invoiceId): int
    {
        return (int) $this->pdo->fetchValue('SELECT COUNT(*) FROM ' . $this->table() . ' WHERE invoice_id = :id', ['id' => $invoiceId]);
    }

    private function table(): string
    {
        $prefix = (string) ServiceLocator::getInstance()->getService(\Okay\Core\Config::class)->get('db_prefix');
        return $prefix . ltrim(InvoicesEntity::getTable(), '_');
    }
}
