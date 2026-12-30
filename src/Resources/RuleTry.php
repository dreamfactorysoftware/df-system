<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\System\Components\RuleError;
use DreamFactory\Core\System\Components\RuleTries;
use DreamFactory\Core\System\Components\ServerPlace;
use DreamFactory\Core\System\Components\SheetScope;

/** system/rule_try: calls the server makes to itself every day to see that the rules hold. */
class RuleTry extends RuleResource
{
    /** Whether this server reaches itself is found out by a run and told in its state. */
    public static function available(): bool
    {
        return RuleTries::available();
    }

    protected function handleGET()
    {
        $this->requireSetUp();
        if ((string)$this->resourcePath !== '') {
            throw RuleError::of(404, 'not_found', "There is nothing at '{$this->name}/{$this->resourcePath}'.");
        }
        $day = $this->request->getParameter('day');
        if ($day !== null && $day !== '' && !ServerPlace::isDay($day)) {
            throw RuleError::of(400, 'day', "'day' is a day such as 2026-12-28.");
        }

        return RuleTries::of(SheetScope::ofSession(fn(string $verb, string $resource) => $this->may($verb, $resource)), $day ?: null);
    }

    protected function getApiDocPaths()
    {
        $text = ['type' => 'string'];
        $number = ['type' => 'integer'];

        return [
            '/' . strtolower($this->name) => [
                'get' => [
                    'summary'     => 'Whether every key gets what its role allows and nothing else, as tried once a day.',
                    'description' => 'For administrators; a restricted admin needs `rule_try` on the system service, sees what it may read elsewhere and is ' .
                        'told the number of the rest. While the server setting `daily_tries` names a time, the server calls itself with every key: one table ' .
                        'its role may read, up to two it may not, and every API once without a key. Only reads, only databases. The keys and the answers are not kept.',
                    'operationId' => 'get' . camelize($this->getServiceName()) . 'RuleTry',
                    'parameters'  => [
                        ['name' => 'day', 'in' => 'query', 'schema' => $text, 'description' => 'A day such as 2026-12-28. Default: the last run.'],
                    ],
                    'responses'   => [
                        '200' => ['description' => 'The run', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
                            'day'         => $text,
                            'state'       => ['type' => 'string', 'enum' => [RuleTries::RUNNING, RuleTries::DONE, RuleTries::CUT, RuleTries::UNREACHABLE, RuleTries::FAILED, RuleTries::STOPPED],
                                'description' => 'cut: at its limit of time. unreachable: this server does not reach itself. stopped: the run did not come to its end.'],
                            'started_at'  => $text,
                            'ended_at'    => $text,
                            'callers'     => ['description' => 'Keys, agents and AI chats that were tried.'] + $number,
                            'allowed_ok'  => $number,
                            'refusals_ok' => $number,
                            'wrong'       => $number,
                            'limited'     => ['description' => 'Stopped by a rate limit: says nothing about rights.'] + $number,
                            'not_tried'   => $number,
                            'not_tried_why' => ['type' => 'object', 'description' => 'The same by reason.'],
                            'hidden'      => ['description' => 'Results a restricted admin is not shown.'] + $number,
                            'results'     => ['type' => 'array', 'description' => 'What is not as it should be comes first.', 'items' => ['type' => 'object', 'properties' => [
                                'caller' => $text, 'rights' => $text, 'service' => $text, 'table' => $text,
                                'want'   => ['type' => 'string', 'enum' => ['answer', 'refusal']],
                                'status' => ['description' => '0: no answer in time.'] + $number,
                                'result' => ['type' => 'string', 'enum' => ['as_it_should', 'not_refused', 'refused', 'broken', 'limited']],
                                'at'     => $text,
                            ]]],
                        ]]]]],
                        '404' => ['description' => 'No run on that day: `error.context.code` is not_recorded, `first` the first day there is.'],
                    ],
                ],
            ],
        ];
    }
}
