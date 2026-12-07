<?php
namespace server\landcloud\lib;

class LandCloudRenewalGateway implements RenewalGateway
{
    private $client;

    public function __construct(LandCloudApiClient $client)
    {
        $this->client = $client;
    }

    public function renew($serviceId, $idempotencyKey)
    {
        return $this->client->renew($serviceId, $idempotencyKey);
    }

    public function service($serviceId)
    {
        return $this->client->service($serviceId);
    }

    public function task($taskId)
    {
        return $this->client->task($taskId);
    }
}
