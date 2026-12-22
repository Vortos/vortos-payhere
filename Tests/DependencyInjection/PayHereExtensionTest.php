<?php

declare(strict_types=1);

namespace Vortos\PayHere\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vortos\PayHere\DependencyInjection\PayHereExtension;
use Vortos\PayHere\Gateway\PayHereGateway;
use Vortos\PayHere\Merchant\ConfiguredMerchantDirectory;
use Vortos\PayHere\Webhook\PayHereIpnController;

/** When the rail is wired, and with whose account. */
final class PayHereExtensionTest extends TestCase
{
    private const KEYS = ['PAYHERE_MODE', 'PAYHERE_MERCHANT_ID', 'PAYHERE_MERCHANT_SECRET', 'PAYHERE_APP_ID', 'PAYHERE_APP_SECRET', 'PAYHERE_NOTIFY_URL', 'PAYHERE_SELLER_ACCOUNTS'];

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $_ENV)) {
                $this->saved[$key] = $_ENV[$key];
            }
            unset($_ENV[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            unset($_ENV[$key]);
        }
        foreach ($this->saved as $key => $value) {
            $_ENV[$key] = $value;
        }
    }

    public function testNothingIsWiredWithoutAnAccountOrSellersAccounts(): void
    {
        $container = $this->load([]);

        self::assertFalse($container->hasDefinition(PayHereGateway::class));
        self::assertFalse($container->hasDefinition(PayHereIpnController::class));
    }

    public function testTheDeploymentsOwnAccountWiresTheRailWithThatAccount(): void
    {
        $container = $this->load(['PAYHERE_MERCHANT_ID' => '1221149', 'PAYHERE_MERCHANT_SECRET' => 'secret', 'PAYHERE_NOTIFY_URL' => 'https://api.example.com/webhooks/payhere']);

        self::assertTrue($container->hasDefinition(PayHereGateway::class));
        self::assertTrue($container->hasDefinition('vortos_payhere.configured_merchant'));
    }

    public function testSellersAccountsWireTheRailWithNoAccountOfItsOwn(): void
    {
        $container = $this->load(['PAYHERE_SELLER_ACCOUNTS' => 'true', 'PAYHERE_NOTIFY_URL' => 'https://api.example.com/webhooks/payhere']);

        self::assertTrue($container->hasDefinition(PayHereGateway::class));
        self::assertTrue($container->hasDefinition(PayHereIpnController::class));
        self::assertFalse($container->hasDefinition('vortos_payhere.configured_merchant'));
        self::assertNull($container->getDefinition(ConfiguredMerchantDirectory::class)->getArgument('$merchant'));
        self::assertTrue($container->getParameter('vortos_payhere.seller_accounts'));
    }

    public function testSellersAccountsWithoutANotifyUrlRefuseToBoot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->load(['PAYHERE_SELLER_ACCOUNTS' => '1']);
    }

    /** @param array<string, string> $env */
    private function load(array $env): ContainerBuilder
    {
        foreach ($env as $key => $value) {
            $_ENV[$key] = $value;
        }

        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir() . '/payhere-extension-test-' . bin2hex(random_bytes(4)));
        $container->setParameter('kernel.env', 'test');
        (new PayHereExtension())->load([], $container);

        return $container;
    }
}
