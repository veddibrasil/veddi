<?php

namespace App\Exceptions;

/**
 * A assinatura no cartão só muda de valor recriando-a, e não há cartão salvo utilizável
 * (sem token ou token recusado): o cliente precisa informar o cartão de novo.
 */
class SavedCardUnavailableException extends SubscriptionBillingException {}
