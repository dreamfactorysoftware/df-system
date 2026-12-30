<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Exceptions\RestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;

/**
 * A call to the system service from within a request, with the rights of the person who made that: taking changes back,
 * and changes of several records at once. It is let in or refused as if the person had sent it.
 */
class SystemCall
{
    /**
     * Middleware of the API that other packages add for single system resources: who may manage administrators and
     * their roles, and the report of changed services. A call from here passes them like one from outside.
     */
    const MIDDLEWARE = ['df.handle_restricted_admin', 'df.handle_restricted_admin_role', 'df.service_level_audit'];

    /**
     * @param string $resource "role/4"
     * @param array  $payload  the body
     * @param array  $query    parameters of the address, such as ['regenerate' => 'true']
     *
     * @return array what the call answers
     * @throws RestException when it was refused or failed, with its status, message and context
     */
    public static function send(string $resource, string $verb, array $payload = [], array $query = [], string $service = 'system'): array
    {
        $request = Request::create(
            '/' . trim((string)config('df.api_route_prefix', 'api'), '/') . "/v2/$service/$resource" . ($query ? '?' . http_build_query($query) : ''),
            $verb,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            json_encode((object)$payload)
        );
        $aliases = app('router')->getMiddleware();
        $response = (new Pipeline(app()))
            ->send($request)
            ->through(array_values(array_intersect_key($aliases, array_flip(static::MIDDLEWARE))))
            ->then(function () use ($service, $verb, $resource, $payload, $query) {
                // A call that failed is answered, not thrown.
                $response = \ServiceManager::handleRequest($service, $verb, $resource, $query, [], $payload);

                return new JsonResponse((array)$response->getContent(), $response->getStatusCode());
            });
        $status = $response->getStatusCode();
        $answer = (array)json_decode((string)$response->getContent(), true);
        if ($status >= 300) {
            $error = (array)($answer['error'] ?? []);
            throw new RestException($status, (string)($error['message'] ?? 'The change could not be made.'), null, null, $error['context'] ?? null);
        }

        return $answer;
    }
}
