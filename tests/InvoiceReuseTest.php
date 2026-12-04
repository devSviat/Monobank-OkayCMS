<?php

namespace Modules\Sviat\Monobank;

use Okay\Core\EntityFactory;
use Okay\Modules\Sviat\Monobank\Api\MonobankClient;
use Okay\Modules\Sviat\Monobank\Entities\InvoicesEntity;
use Okay\Modules\Sviat\Monobank\Payment\InvoiceReuse;
use Okay\Modules\Sviat\Monobank\Payment\PaymentProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Повторне «Оплатити» не створює другий робочий рахунок, а скасовує модуль лише рахунок,
 * про який Monobank щойно сказав, що за ним не платили.
 */
class InvoiceReuseTest extends TestCase
{
    private array $calls = [];

    /** @return iterable<string, array{list<array{string,int,int}>, array<string,?string>, ?string, list<string>}> */
    public static function cases(): iterable
    {
        // [invoice_id, amount, paid] від найновішого; статус Monobank за invoice_id (null — не відповів)
        yield 'no invoices yet: create' => [[], [], null, []];
        yield 'open invoice for the same amount is reused' => [[['a', 43000, 0]], ['a' => 'created'], 'https://pay.example.test/a', ['status:a']];
        yield 'payment in progress: back to the order, nothing new' => [[['a', 43000, 0]], ['a' => 'processing'], '', ['status:a']];
        yield 'paid without webhook yet: applied, back to the order' => [[['a', 43000, 0]], ['a' => 'success'], '', ['status:a', 'apply:a']];
        yield 'hold without webhook yet: applied' => [[['a', 43000, 0]], ['a' => 'hold'], '', ['status:a', 'apply:a']];
        yield 'expired invoice: create' => [[['a', 43000, 0]], ['a' => 'expired'], null, ['status:a']];
        yield 'failed invoice: create' => [[['a', 43000, 0]], ['a' => 'failure'], null, ['status:a']];
        yield 'open invoice for an old amount is removed, then create' => [[['a', 42000, 0]], ['a' => 'created'], null, ['status:a', 'remove:a']];
        yield 'old amount in progress is not removed' => [[['a', 42000, 0]], ['a' => 'processing'], '', ['status:a']];
        yield 'old amount paid is not removed' => [[['a', 42000, 0]], ['a' => 'success'], '', ['status:a', 'apply:a']];
        yield 'Monobank silent: create as before' => [[['a', 43000, 0]], ['a' => null], null, ['status:a']];
        yield 'already claimed invoice is not asked about' => [[['a', 43000, 1]], [], null, []];
        yield 'older open invoice is found past an expired one' => [[['b', 43000, 0], ['a', 43000, 0]], ['b' => 'expired', 'a' => 'created'], 'https://pay.example.test/a', ['status:b', 'status:a']];
        yield 'at most three status checks' => [
            [['d', 1, 0], ['c', 1, 0], ['b', 1, 0], ['a', 43000, 0]],
            ['d' => 'expired', 'c' => 'expired', 'b' => 'expired', 'a' => 'created'],
            null,
            ['status:d', 'status:c', 'status:b'],
        ];
    }

    /**
     * @param list<array{string,int,int}> $rows
     * @param array<string,?string> $statuses
     * @param list<string> $expectedCalls
     */
    #[DataProvider('cases')]
    public function testFind(array $rows, array $statuses, ?string $expected, array $expectedCalls): void
    {
        $invoices = $this->createStub(InvoicesEntity::class);
        $invoices->method('recentForOrder')->willReturn(array_map(
            fn (array $r) => (object) ['invoice_id' => $r[0], 'amount' => $r[1], 'paid' => $r[2], 'page_url' => 'https://pay.example.test/' . $r[0]],
            $rows
        ));
        $factory = $this->createStub(EntityFactory::class);
        $factory->method('get')->willReturn($invoices);

        $calls = &$this->calls;
        $client = new class ($statuses, $calls) extends MonobankClient {
            public function __construct(private array $statuses, private array &$calls) {}
            public function getInvoiceStatus(string $token, string $invoiceId): ?array
            {
                $this->calls[] = 'status:' . $invoiceId;
                $status = $this->statuses[$invoiceId] ?? null;
                return $status === null ? null : ['invoiceId' => $invoiceId, 'status' => $status];
            }
            public function removeInvoice(string $token, string $invoiceId): bool
            {
                $this->calls[] = 'remove:' . $invoiceId;
                return true;
            }
        };

        $processor = $this->createStub(PaymentProcessor::class);
        $processor->method('apply')->willReturnCallback(function (array $data) {
            $this->calls[] = 'apply:' . $data['invoiceId'];
            return true;
        });

        $result = new InvoiceReuse($client, $factory, $processor)->find(7, 'token', 43000);

        self::assertSame($expected, $result);
        self::assertSame($expectedCalls, $this->calls);
    }
}
