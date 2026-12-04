<?php

namespace Modules\Sviat\Monobank;

use Okay\Core\EntityFactory;
use Okay\Core\Notify;
use Okay\Core\Settings;
use Okay\Entities\CurrenciesEntity;
use Okay\Entities\OrderHistoryEntity;
use Okay\Entities\OrdersEntity;
use Okay\Entities\PaymentsEntity;
use Okay\Modules\Sviat\Monobank\Api\MonobankClient;
use Okay\Modules\Sviat\Monobank\Entities\InvoicesEntity;
use Okay\Modules\Sviat\Monobank\Payment\MoneyConverter;
use Okay\Modules\Sviat\Monobank\Payment\PaymentProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Оплачений рахунок: позначка «оплачено», листи, закриття замовлення (списання
 * залишків) і запис з деталями платежу. Усе це відбувається рівно один раз на рахунок
 * і лише тоді, коли сума й валюта збігаються із замовленням. Оплата, яку модуль не
 * зарахував (друга оплата, не та сума), не губиться: запис в історії й лист на адресу
 * для замовлень, теж один раз на рахунок.
 */
class PaidWebhookTest extends TestCase
{
    private const array APPLIED = ['update:paid=1', 'emailOrderUser:7', 'emailOrderAdmin:7', 'close:7', 'history:7'];
    private const array REVIEW  = ['history:7', 'email:orders@example.test'];

    private array $calls = [];

    /** @return iterable<string, array{array<string, mixed>, int, list<string>, list<string>}> */
    public static function cases(): iterable
    {
        $ok = ['reference' => 'secret', 'status' => 'success', 'invoiceId' => 'inv1', 'amount' => 43000, 'ccy' => 980, 'paymentInfo' => ['maskedPan' => '4444**1902']];
        yield 'success marks the order paid' => [$ok, 0, [], self::APPLIED];
        yield 'status in another case still counts' => [['status' => 'SUCCESS'] + $ok, 0, [], self::APPLIED];
        yield 'hold counts as paid' => [['status' => 'hold'] + $ok, 0, [], self::APPLIED];
        yield 'repeated webhook for the same invoice does nothing' => [$ok, 1, ['inv1'], []];
        yield 'same invoice claimed by a status check does nothing' => [$ok, 0, ['inv1'], []];
        yield 'another invoice paid for a paid order goes to review' => [['invoiceId' => 'inv2'] + $ok, 1, ['inv1'], self::REVIEW];
        yield 'amount mismatch goes to review, order stays unpaid' => [['amount' => 42999] + $ok, 0, [], self::REVIEW];
        yield 'amount mismatch is reported once' => [['amount' => 42999] + $ok, 0, ['inv1'], []];
        yield 'currency mismatch goes to review' => [['ccy' => 840] + $ok, 0, [], self::REVIEW];
        yield 'processing is not a payment' => [['status' => 'processing'] + $ok, 0, [], []];
        yield 'created is not a payment' => [['status' => 'created'] + $ok, 0, [], []];
    }

    /** @param list<string> $claimed рахунки, оплату за якими вже проведено */
    #[DataProvider('cases')]
    public function testPaidWebhook(array $webhook, int $alreadyPaid, array $claimed, array $expected): void
    {
        $this->processor($alreadyPaid, $claimed)->apply($webhook);

        self::assertSame($expected, $this->calls);
    }

    /** @param list<string> $claimed */
    private function processor(int $paid, array $claimed): PaymentProcessor
    {
        $orders = $this->createStub(OrdersEntity::class);
        $orders->method('findOne')->willReturn((object) ['id' => 7, 'url' => 'secret', 'paid' => $paid, 'payment_method_id' => 3, 'total_price' => 430]);
        $orders->method('update')->willReturnCallback(function ($id, $data) {
            $this->calls[] = 'update:paid=' . $data['paid'];
            return $id;
        });
        $orders->method('close')->willReturnCallback(function ($id) { $this->calls[] = 'close:' . $id; return true; });

        $payments = $this->createStub(PaymentsEntity::class);
        $payments->method('findOne')->willReturn((object) ['id' => 3, 'currency_id' => 1]);
        $payments->method('getPaymentSettings')->willReturn(['monobank_api_token' => '']);

        $currencies = $this->createStub(CurrenciesEntity::class);
        $currencies->method('findOne')->willReturn((object) ['id' => 1, 'code' => 'UAH', 'cents' => 2, 'rate_from' => 1, 'rate_to' => 1]);

        $history = $this->createStub(OrderHistoryEntity::class);
        $history->method('add')->willReturnCallback(function ($data) { $this->calls[] = 'history:' . $data['order_id']; return 1; });

        $invoices = new class ($claimed) extends InvoicesEntity {
            public function __construct(private array $claimed) {}
            public function claimPayment(int $orderId, string $invoiceId, int $amount): bool
            {
                if (in_array($invoiceId, $this->claimed, true)) {
                    return false;
                }
                $this->claimed[] = $invoiceId;
                return true;
            }
        };

        $factory = $this->createStub(EntityFactory::class);
        $factory->method('get')->willReturnCallback(fn (string $class) => match ($class) {
            OrdersEntity::class => $orders,
            PaymentsEntity::class => $payments,
            CurrenciesEntity::class => $currencies,
            OrderHistoryEntity::class => $history,
            InvoicesEntity::class => $invoices,
        });

        $notify = $this->createStub(Notify::class);
        $notify->method('emailOrderUser')->willReturnCallback(function ($id) { $this->calls[] = 'emailOrderUser:' . $id; return true; });
        $notify->method('emailOrderAdmin')->willReturnCallback(function ($id) { $this->calls[] = 'emailOrderAdmin:' . $id; return true; });
        $notify->method('email')->willReturnCallback(function ($to) { $this->calls[] = 'email:' . $to; });

        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(fn ($param) => $param === 'order_email' ? 'orders@example.test' : '');

        $client = new class extends MonobankClient {
            public function __construct() {}
            public function getFiscalCheck(string $token, string $invoiceId): ?array { return null; }
        };

        return new PaymentProcessor(new NullLogger(), $client, new MoneyConverter(), $factory, $notify, $settings);
    }
}
