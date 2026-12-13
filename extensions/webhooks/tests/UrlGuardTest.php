<?php

declare(strict_types=1);

use App\Exceptions\InvariantViolationException;
use DonorOS\Webhooks\Services\UrlGuard;
use DonorOS\Webhooks\Testing\FakeHostResolver;

beforeEach(function () {
    $this->hosts = FakeHostResolver::install();
});

/*
 * Where a webhook may be sent. The server makes the request, so an address
 * that leads back to the server, to its private network, or to a cloud
 * host's metadata service is refused.
 */

it('admits an address whose host resolves to public addresses only', function () {
    $this->hosts->point('hooks.example.org', ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']);

    $target = app(UrlGuard::class)->check(' https://Hooks.Example.org:8443/donoros?source=crm ');

    expect($target->url)->toBe('https://Hooks.Example.org:8443/donoros?source=crm')
        ->and($target->host)->toBe('hooks.example.org')
        ->and($target->port)->toBe(8443)
        ->and($target->addresses)->toBe(['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'])
        ->and($target->pin())->toBe('hooks.example.org:8443:93.184.216.34,2606:2800:220:1:248:1893:25c8:1946');
});

it('pins a host name to the default port of its scheme', function (string $url, string $pin) {
    expect(app(UrlGuard::class)->check($url)->pin())->toBe($pin);
})->with([
    'https' => ['https://hooks.example.org/donoros', 'hooks.example.org:443:93.184.216.34'],
    'http' => ['http://hooks.example.org/donoros', 'hooks.example.org:80:93.184.216.34'],
]);

it('needs no pin for a host given as an IP address', function (string $url) {
    expect(app(UrlGuard::class)->check($url)->pin())->toBeNull();
})->with([
    'IPv4' => 'https://93.184.216.34/donoros',
    'IPv6' => 'https://[2606:2800:220:1:248:1893:25c8:1946]/donoros',
]);

it('refuses a host that resolves to a private or reserved address', function (string $address) {
    $this->hosts->point('hooks.example.org', [$address]);

    expect(fn () => app(UrlGuard::class)->check('https://hooks.example.org/donoros'))
        ->toThrow(InvariantViolationException::class, 'The host hooks.example.org is on a private or reserved network');
})->with([
    'loopback' => '127.0.0.1',
    'loopback, further in' => '127.8.9.10',
    'private, 10/8' => '10.0.0.5',
    'private, 172.16/12' => '172.31.255.254',
    'private, 192.168/16' => '192.168.1.20',
    'link-local, where cloud metadata lives' => '169.254.169.254',
    'carrier-grade NAT' => '100.64.0.1',
    'this network' => '0.0.0.0',
    'benchmarking' => '198.18.0.1',
    'documentation' => '203.0.113.9',
    'multicast' => '224.0.0.1',
    'broadcast' => '255.255.255.255',
    'IPv6 loopback' => '::1',
    'IPv6 unspecified' => '::',
    'IPv6 unique local' => 'fd12:3456:789a::1',
    'IPv6 link-local' => 'fe80::1',
    'IPv6 multicast' => 'ff02::1',
    'IPv4-mapped loopback' => '::ffff:127.0.0.1',
    'IPv4-mapped private' => '::ffff:10.0.0.5',
    'NAT64 of a private address' => '64:ff9b::a00:5',
    '6to4' => '2002:a00:5::1',
    'not an address at all' => 'localhost',
]);

it('admits the public addresses beside those ranges', function (string $address) {
    $this->hosts->point('hooks.example.org', [$address]);

    expect(app(UrlGuard::class)->check('https://hooks.example.org/donoros')->addresses)->toBe([$address]);
})->with([
    'below 10/8' => '9.255.255.255',
    'above 10/8' => '11.0.0.1',
    'below 172.16/12' => '172.15.255.255',
    'above 172.16/12' => '172.32.0.1',
    'above 192.168/16' => '192.169.0.1',
    'above 100.64/10' => '100.128.0.1',
    'above 169.254/16' => '169.255.0.1',
    'above 127/8' => '128.0.0.1',
    'IPv4-mapped public' => '::ffff:93.184.216.34',
    'NAT64 of a public address' => '64:ff9b::5db8:d822',
    'IPv6 global' => '2606:4700::1111',
]);

it('refuses a host when any address it resolves to is private', function () {
    $this->hosts->point('hooks.example.org', ['93.184.216.34', '10.0.0.5']);

    expect(fn () => app(UrlGuard::class)->check('https://hooks.example.org/donoros'))
        ->toThrow(InvariantViolationException::class, 'private or reserved network');
});

it('refuses a private address given in place of a host name', function (string $url) {
    expect(fn () => app(UrlGuard::class)->check($url))
        ->toThrow(InvariantViolationException::class, 'private or reserved network');
})->with([
    'loopback' => 'https://127.0.0.1/hook',
    'IPv6 loopback' => 'https://[::1]/hook',
    'private, with a port' => 'https://10.0.0.5:8080/hook',
    'cloud metadata' => 'https://169.254.169.254/latest/meta-data/',
    'IPv4-mapped loopback' => 'https://[::ffff:127.0.0.1]/hook',
]);

it('refuses a host that cannot be found', function () {
    $this->hosts->point('gone.example.org', []);

    expect(fn () => app(UrlGuard::class)->check('https://gone.example.org/donoros'))
        ->toThrow(InvariantViolationException::class, 'The host gone.example.org could not be found.');
});

it('refuses what is not a plain web address', function (string $url, string $reason) {
    expect(fn () => app(UrlGuard::class)->check($url))->toThrow(InvariantViolationException::class, $reason);
})->with([
    'nothing' => ['', 'Enter a full address'],
    'no scheme' => ['hooks.example.org/donoros', 'Enter a full address'],
    'no host' => ['https:///donoros', 'Enter a full address'],
    'another scheme' => ['ftp://hooks.example.org/donoros', 'The address must begin with https:// or http://.'],
    'a script' => ['javascript://hooks.example.org/%0Aalert(1)', 'The address must begin with'],
    'a user name' => ['https://admin@hooks.example.org/donoros', 'The address cannot carry a user name or password.'],
    'a password' => ['https://admin:secret@hooks.example.org/donoros', 'The address cannot carry a user name or password.'],
    'a backslash' => ['https://hooks.example.org\\@127.0.0.1/donoros', 'Enter a full address'],
    'a space' => ['https://hooks.example.org/don oros', 'Enter a full address'],
    'a line break' => ["https://hooks.example.org/donoros\r\nX-Injected: 1", 'Enter a full address'],
    'IPv4 in one number' => ['https://2130706433/donoros', 'Enter a full address'],
    'IPv4 in hexadecimal' => ['https://0x7f.0.0.1/donoros', 'Enter a full address'],
    'IPv4 in octal' => ['https://0177.0.0.1/donoros', 'Enter a full address'],
    'IPv4 cut short' => ['https://127.1/donoros', 'Enter a full address'],
    'IPv4 with a trailing dot' => ['https://127.0.0.1./donoros', 'Enter a full address'],
    'an encoded host' => ['https://%31%32%37.0.0.1/donoros', 'Enter a full address'],
    'an IPv6 zone' => ['https://[fe80::1%25eth0]/donoros', 'Enter a full address'],
]);

it('requires https in production', function () {
    expect(app(UrlGuard::class)->check('http://hooks.example.org/donoros')->port)->toBe(80);

    $this->app['env'] = 'production';

    expect(fn () => app(UrlGuard::class)->check('http://hooks.example.org/donoros'))
        ->toThrow(InvariantViolationException::class, 'The address must begin with https://.');

    expect(app(UrlGuard::class)->check('https://hooks.example.org/donoros')->port)->toBe(443);
});

it('follows the https setting where one is given', function () {
    config(['donoros-webhooks.require_https' => true]);

    expect(fn () => app(UrlGuard::class)->check('http://hooks.example.org/donoros'))
        ->toThrow(InvariantViolationException::class, 'The address must begin with https://.');

    $this->app['env'] = 'production';
    config(['donoros-webhooks.require_https' => false]);

    expect(app(UrlGuard::class)->check('http://hooks.example.org/donoros')->port)->toBe(80);
});

it('takes an empty https setting as none', function () {
    $this->app['env'] = 'production';
    config(['donoros-webhooks.require_https' => '']);

    expect(fn () => app(UrlGuard::class)->check('http://hooks.example.org/donoros'))
        ->toThrow(InvariantViolationException::class, 'The address must begin with https://.');
});

it('admits a private network only where the operator allows it, and never link-local', function (string $address, bool $admitted) {
    config(['donoros-webhooks.allow_private_network' => true]);
    $this->hosts->point('receiver.internal', [$address]);

    $check = fn () => app(UrlGuard::class)->check('https://receiver.internal/donoros');

    $admitted
        ? expect($check()->addresses)->toBe([$address])
        : expect($check)->toThrow(InvariantViolationException::class, 'private or reserved network');
})->with([
    'loopback' => ['127.0.0.1', true],
    'private' => ['10.0.0.5', true],
    'carrier-grade NAT' => ['100.64.0.1', true],
    'IPv6 loopback' => ['::1', true],
    'IPv6 unique local' => ['fd12:3456:789a::1', true],
    'link-local' => ['169.254.169.254', false],
    'IPv6 link-local' => ['fe80::1', false],
    'this network' => ['0.0.0.0', false],
    'multicast' => ['224.0.0.1', false],
]);
