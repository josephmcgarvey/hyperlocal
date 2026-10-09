<?php

use App\Rules\HostPort;
use Illuminate\Support\Facades\Validator;

function hostPortRejects(?string $value): bool
{
    return Validator::make(['address' => $value], ['address' => [new HostPort]])->fails();
}

it('accepts a bare host and port', function (string $value) {
    expect(hostPortRejects($value))->toBeFalse();
})->with([
    'a hostname' => 'relay.example.com:3478',
    'an IPv4 address' => '203.0.113.9:51827',
    'a bracketed IPv6 address' => '[2001:db8::1]:3478',
    'the lowest port' => 'localhost:1',
    'the highest port' => 'relay.example.com:65535',
    'surrounding whitespace' => '  relay.example.com:3478  ',
]);

it('rejects anything the agent could not resolve as a UDP address', function (string $value) {
    expect(hostPortRejects($value))->toBeTrue();
})->with([
    // The exact value that silently disabled relaying in production.
    'the URL that broke relaying' => 'https://relay.example.com/2c81b4a1a0ee9cd3f749c7d34f02622e',
    'a scheme on an otherwise valid address' => 'udp://relay.example.com:3478',
    'a trailing path' => 'relay.example.com:3478/sessions',
    'no port at all' => 'relay.example.com',
    'an empty port' => 'relay.example.com:',
    'a port that is not a number' => 'relay.example.com:http',
    'a port above the range' => 'relay.example.com:70000',
    'port zero' => 'relay.example.com:0',
    'an unbracketed IPv6 address' => '2001:db8::1:3478',
    'an unclosed bracket' => '[2001:db8::1:3478',
    'no host before the port' => ':3478',
]);

it('leaves absence to the field, which may legitimately be blank', function (?string $value) {
    expect(hostPortRejects($value))->toBeFalse();
})->with([
    'null' => null,
    'empty' => '',
    'whitespace' => '   ',
]);
