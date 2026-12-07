<?php
namespace server\landcloud\logic;

class ReadOnlyProbe
{
    public static function run($client)
    {
        $terms = $client->terms();
        $wallet = $client->wallet();
        $plans = $client->plans();

        $purchaseEnabled = 0;
        $available = 0;
        $unverified = 0;
        foreach ($plans as $plan) {
            if ($plan['purchase_enabled']) {
                $purchaseEnabled++;
                if (!$plan['availability_unverified']) {
                    $available += $plan['available'];
                }
            }
            if ($plan['availability_unverified']) {
                $unverified++;
            }
        }

        return [
            'read_only' => true,
            'terms' => $terms,
            'wallet' => $wallet,
            'plan_count' => count($plans),
            'purchase_enabled_count' => $purchaseEnabled,
            'available_total' => $available,
            'availability_unverified_count' => $unverified,
            'plans' => array_slice($plans, 0, 100),
            'checked_at' => time(),
        ];
    }
}
