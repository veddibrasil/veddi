<?php

$app = require __DIR__.'/../layout/boot.php';
$app->booted(function () use ($app) {
    // Asaas falso: o cartão "paga" e a assinatura segue ativa. Nenhuma chamada externa sai daqui.
    $asaas = \Mockery::mock(\App\Contracts\AsaasServiceInterface::class)->shouldIgnoreMissing();
    $asaas->shouldReceive('getSubscriptionPayments')->andReturn([]);
    $asaas->shouldReceive('getSubscription')->andReturnUsing(fn ($id) => [
        'id' => $id, 'status' => 'ACTIVE', 'deleted' => false, 'value' => 59.0,
        'nextDueDate' => now()->addDays(20)->toDateString(), 'billingType' => 'CREDIT_CARD',
    ]);
    $asaas->shouldReceive('getPendingSubscriptionPayments')->andReturnUsing(fn ($id) => [
        ['id' => 'pay_proxima', 'status' => 'PENDING', 'value' => 59.0, 'dueDate' => now()->addDays(20)->toDateString()],
    ]);
    $asaas->shouldReceive('updateSubscriptionValue')->andReturnUsing(fn ($id, $value) => ['id' => $id, 'status' => 'ACTIVE', 'value' => $value]);
    $asaas->shouldReceive('createCreditCardCharge')->andReturn(['id' => 'pay_fake', 'status' => 'CONFIRMED']);
    $asaas->shouldReceive('getCustomerOverduePayments')->andReturn([]);
    $asaas->shouldReceive('cancelSubscription')->andReturnNull();
    $app->instance(\App\Contracts\AsaasServiceInterface::class, $asaas);
});

return $app;
