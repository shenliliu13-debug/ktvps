<?php
namespace server\landcloud\lib;

interface PurchaseGateway
{
    public function quote($planId);

    public function createOrder(array $snapshot, $idempotencyKey);

    public function order($orderId);

    public function service($serviceId);

    public function task($taskId);

    public function credentials($serviceId);
}
