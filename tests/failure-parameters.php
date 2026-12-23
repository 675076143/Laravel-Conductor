<?php

use Robin6750\LaravelConductor\Services\FailureParameters;
use Illuminate\Http\Request;

final class ParameterProbe
{
    protected string $command = 'inventory:sync';
    private array $parameters = ['shopId' => 17, 'flags' => [true, null], 'accessToken' => 'never-show'];
    public function __wakeup(): void { throw new RuntimeException('Do not instantiate jobs'); }
}

$raw = json_encode(['uuid' => $failedId, 'data' => ['command' => serialize(new ParameterProbe())]]);
$data = FailureParameters::inspect($raw, $failedId);
checkOrder($data['parameters']->parameters['shopId'] === 17 && $data['parameters']->command === 'inventory:sync'
    && !str_contains(json_encode($data), 'never-show'), 'inspect protected and private inputs without wakeup');
checkOrder(isset(FailureParameters::inspect(substr($raw, 1), $failedId)['notice']), 'reject malformed payload');
checkOrder(isset(FailureParameters::inspect(str_repeat('a', 524289), $failedId)['notice']), 'bounded input');
checkOrder(isset(FailureParameters::inspect($raw, $oldId)['notice']), 'verify UUID');
foreach ([$failedId, $oldId] as $id) {
    foreach ([false, true] as $allowed) {
        $request = Request::create('/'.config('conductor.path').'/failed', 'GET', ['parameters' => $id, 'legacy' => (int) ($id === $oldId)]);
        if ($allowed) {
            $request->setUserResolver(fn () => new class {
                public function can($ability) { return $ability === config('conductor.retry_ability'); }
            });
        }
        $app->instance('request', $request);
        $response = $app['router']->dispatch($request);
        checkOrder($response->status() === ($allowed ? 200 : 403), 'failure parameter permission');
        checkOrder(str_contains($response->getContent(), 'ordinary-failure') === $allowed, 'native and legacy parameters');
        checkOrder(str_contains($response->headers->get('Cache-Control'), 'no-store'), 'private response');
    }
}
