<?php

return [
    // Comma-separated hostnames, IP addresses and CIDR ranges on the internal network that remote URLs may
    // point at, e.g. "soap.corp.local,10.20.0.0/16". Applies to SOAP WSDL, endpoint and proxy hosts, package,
    // app and data import URLs, file uploads and email attachments given by URL, and redirects followed by
    // outbound requests. Hostnames match exactly; addresses and ranges match the address the host resolves
    // to. List only the destinations DreamFactory needs. Empty by default.
    'outbound_allowed_hosts' => env('DF_OUTBOUND_ALLOWED_HOSTS', ''),
    // Administrators can make a link that shows an API key once and then ends (system/key_link). When off, such links
    // can be neither made nor opened. Administrators can override this at runtime with
    // system/server_setting/key_links.
    'key_links'              => filter_var(env('DF_KEY_LINKS', true), FILTER_VALIDATE_BOOLEAN) ? 'on' : 'off',
    // When the server tries every day whether its rules hold (df:rule-try): off, 02:00, 04:00, 06:00 or 22:00, in the
    // time zone of the server's address. Off by default, because it makes calls to the databases behind the APIs.
    // Administrators can override this at runtime with system/server_setting/daily_tries.
    'daily_tries'            => env('DF_DAILY_TRIES', 'off'),
    // The address databases see when this server connects to them, for whoever has to let it through their firewall,
    // e.g. "203.0.113.7". Without it, the server names an address only where it knows its own.
    'outgoing_address'       => env('DF_OUTGOING_ADDRESS', ''),
];
