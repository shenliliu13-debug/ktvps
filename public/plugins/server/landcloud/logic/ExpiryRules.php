<?php
namespace server\landcloud\logic;

/** Pure read-only comparison for local and upstream service expiry times. */
class ExpiryRules
{
    const TOLERANCE_SECONDS = 60;

    public static function evaluate(array $local, $upstream, $error = '')
    {
        $reasons = [];
        $upstreamExpiry = null;
        $difference = null;
        $earlier = '';

        if ($error !== '') {
            $binding = strpos((string)$error, '绑定') !== false;
            $reasons[] = [
                'code' => $binding ? 'BINDING_INVALID' : 'QUERY_UNVERIFIED',
                'message' => $binding
                    ? '本地产品与上游服务绑定不完整或已变更，需人工核实'
                    : self::safeError($error),
            ];
        } elseif (!is_array($upstream)) {
            $reasons[] = [
                'code' => 'SERVICE_MISSING',
                'message' => '上游未返回绑定的服务，暂时无法核对',
            ];
        } else {
            $serviceId = (string)($local['upstream_service_id'] ?? '');
            if ((string)($upstream['id'] ?? '') !== $serviceId) {
                $reasons[] = [
                    'code' => 'SERVICE_CONFLICT',
                    'message' => '上游返回的服务身份与本地绑定不一致，未采信其到期时间',
                ];
            } else {
                $rawExpiry = $upstream['expires_at'] ?? null;
                if (!is_int($rawExpiry) || $rawExpiry < 1) {
                    $reasons[] = [
                        'code' => 'UPSTREAM_EXPIRY_INVALID',
                        'message' => '上游未返回有效到期时间，暂时无法核对',
                    ];
                } else {
                    $upstreamExpiry = $rawExpiry;
                    if ((int)($local['local_expiry'] ?? 0) < 1) {
                        $reasons[] = [
                            'code' => 'LOCAL_EXPIRY_INVALID',
                            'message' => '本地产品未设置有效到期时间',
                        ];
                    } else {
                        $difference = $upstreamExpiry - (int)$local['local_expiry'];
                        if (abs($difference) > self::TOLERANCE_SECONDS) {
                            $earlier = $difference < 0 ? 'upstream' : 'local';
                            $reasons[] = [
                                'code' => 'EXPIRY_MISMATCH',
                                'message' => $earlier === 'upstream'
                                    ? '上游先到期，上游到期时间早于本地'
                                    : '本地先到期，本地到期时间早于上游',
                            ];
                        }
                    }
                }
            }
        }

        return [
            'upstream_expiry' => $upstreamExpiry,
            'difference_seconds' => $difference,
            'absolute_difference_seconds' => $difference === null ? null : abs($difference),
            'earlier_side' => $earlier,
            'result_code' => $reasons ? $reasons[0]['code'] : 'CONSISTENT',
            'result_label' => $reasons
                ? ($reasons[0]['code'] === 'EXPIRY_MISMATCH' ? '到期时间不一致' : '无法核对')
                : '到期时间一致',
            'normal' => !$reasons,
            'reasons' => $reasons,
            'tolerance_seconds' => self::TOLERANCE_SECONDS,
        ];
    }

    private static function safeError($error)
    {
        $text = trim((string)$error);
        if ($text === '' || strlen($text) > 240 || preg_match('/[\r\n\x00-\x1f\x7f]/', $text)) {
            return '上游查询失败，暂时无法核对';
        }
        if (stripos($text, '超时') !== false || stripos($text, 'timeout') !== false) {
            return '上游查询超时，暂时无法核对';
        }
        if (stripos($text, 'API Key') !== false || stripos($text, '401') !== false) {
            return '上游接口鉴权失败，请检查 API Key';
        }
        if (stripos($text, '启用') !== false || stripos($text, '接口') !== false) {
            return 'LandCloud 接口不可用，请检查接口状态';
        }
        return '上游查询失败，暂时无法核对';
    }
}
