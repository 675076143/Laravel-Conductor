<?php

namespace Robin6750\LaravelConductor\Services;

/** Read the scalar/array subset of a serialized Laravel job without loading PHP classes. */
final class FailureParameters
{
    private int $offset = 0;
    private int $remaining = 2000;

    private function __construct(private string $source) {}

    public static function inspect(string $raw, string $id): array
    {
        if (strlen($raw) > 524288) {
            return ['notice' => '消息超过 512 KiB，未展开'];
        }
        try {
            $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            $command = $payload['data']['command'] ?? null;
            if (($payload['uuid'] ?? null) !== $id || !is_string($command) || !str_starts_with($command, 'O:')) {
                return ['notice' => '参数已加密或消息格式不支持'];
            }
            $reader = new self($command);
            $fields = $reader->read(0);
            if ($reader->offset !== strlen($command) || !is_array($fields)) {
                throw new \UnexpectedValueException();
            }
            // Laravel execution metadata and serialized follow-up jobs are not input arguments.
            foreach (['job','connection','queue','delay','afterCommit','middleware','chained','chainConnection',
                'chainQueue','chainCatchCallbacks','batchId'] as $key) {
                unset($fields[$key]);
            }
            return ['parameters' => (object) $fields];
        } catch (\Throwable) {
            return ['notice' => '参数格式不支持或内容过于复杂'];
        }
    }

    private function token(string $pattern): string
    {
        if (!preg_match($pattern, $this->source, $match, 0, $this->offset)) {
            throw new \UnexpectedValueException();
        }
        $this->offset += strlen($match[0]);
        return $match[1] ?? '';
    }

    private function read(int $depth): mixed
    {
        if ($depth > 12 || --$this->remaining < 0) {
            throw new \OverflowException();
        }
        $type = $this->token('/\G(N;|[bidarROs]:)/');
        if ($type === 'N;') {
            return null;
        }
        if ($type === 's:') {
            $length = (int) $this->token('/\G(\d{1,6}):"/');
            $text = substr($this->source, $this->offset, $length);
            $this->offset += $length;
            $this->token('/\G";/');
            return $text;
        }
        if ($type !== 'a:' && $type !== 'O:') {
            $number = $this->token('/\G([-+0-9.eE]{1,32});/');
            return match ($type) {
                'i:' => (int) $number, 'b:' => (bool) $number, 'd:' => (float) $number,
                default => '[引用]',
            };
        }
        if ($type === 'O:') {
            $this->token('/\G\d+:"[^"]{1,512}":/');
        }
        $size = (int) $this->token('/\G(\d{1,6}):\{/');
        $result = [];
        $hideNext = false;
        for ($i = 0; $i < $size; ++$i) {
            $key = $this->read($depth + 1);
            $value = $this->read($depth + 1);
            if (!is_int($key) && !is_string($key)) {
                throw new \UnexpectedValueException();
            }
            $key = last(explode("\0", (string) $key));
            $previousFlag = $hideNext;
            $hideNext = is_string($value) && preg_match('/^--?(?:password|secret|token|api[-_]key|authorization)$/i', $value);
            if ($previousFlag || preg_match('/password|passwd|pwd|secret|token|authorization|cookie|credential|signature|api.?key|private.?key|access.?key|session|auth.?key|auth.?code|refresh.?key|bank.?card|phone|mobile|email|openid|headers|payload|身份证|手机号|密码/i', $key)) {
                $value = '[已隐藏]';
            } elseif (is_string($value)) {
                if (preg_match('/bearer\s|password|token|secret|signature|api.?key|(?:^|\s)--?authorization|^([aOs]:\d+:|[\[{])|-----BEGIN |https?:\/\/[^\s]+[?@]/i', $value)) {
                    $value = '[已隐藏]';
                } elseif (strlen($value) > 1024) {
                    $value = mb_strcut($value, 0, 1024, 'UTF-8').'…';
                }
            }
            $result[$key] = $value;
        }
        $this->token('/\G\}/');
        return $result;
    }
}
