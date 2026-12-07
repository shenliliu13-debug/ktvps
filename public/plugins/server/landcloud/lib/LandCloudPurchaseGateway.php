<?php
namespace server\landcloud\lib;

class LandCloudPurchaseGateway implements PurchaseGateway
{
    private $client;

    public function __construct(LandCloudApiClient $client)
    {
        $this->client = $client;
    }

    public function quote($planId)
    {
        $terms = $this->client->terms();
        $matched = null;
        foreach ($this->client->plans() as $plan) {
            if ($plan['id'] === $planId) {
                $matched = $plan;
                break;
            }
        }
        if ($matched === null) {
            throw new \DomainException('上游套餐已下架');
        }
        return [
            'plan' => $matched,
            'terms_version' => $terms['version'],
        ];
    }

    public function createOrder(array $snapshot, $idempotencyKey)
    {
        return $this->client->createOrder(
            $snapshot['plan_id'],
            $snapshot['plan']['quote'],
            $snapshot['terms_version'],
            $idempotencyKey
        );
    }

    public function order($orderId)
    {
        return $this->client->order($orderId);
    }

    public function service($serviceId)
    {
        return $this->client->service($serviceId);
    }

    public function task($taskId)
    {
        return $this->client->task($taskId);
    }

    public function credentials($serviceId)
    {
        return $this->client->credentials($serviceId);
    }
}
