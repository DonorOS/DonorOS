<?php

declare(strict_types=1);

use App\Exceptions\GatewayUnavailableException;
use DonorOS\AuthorizeNet\Data\Reply;
use DonorOS\AuthorizeNet\Services\ApiClient;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * How the driver speaks to Authorize.net's API: what a request holds, where
 * it goes, how an answer is read, and what a failure is allowed to say.
 */

it('posts XML to the account\'s own system, with the credentials first', function (string $environment, string $address) {
    FakeAuthorizeNet::install();
    FakeAuthorizeNet::connect(environment: $environment);

    $reply = app(ApiClient::class)->ask('getMerchantDetailsRequest');

    expect($reply->isOk())->toBeTrue()
        ->and($reply->text('merchantName'))->toBe('Riverbend Community Fund');

    Http::assertSent(function (Request $request) use ($address): bool {
        return $request->url() === $address
            && $request->method() === 'POST'
            && $request->hasHeader('Content-Type', 'text/xml')
            && str_starts_with($request->body(), '<?xml version="1.0"')
            && str_contains($request->body(), '<getMerchantDetailsRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd"><merchantAuthentication><name>'.FakeAuthorizeNet::LOGIN_ID.'</name><transactionKey>'.FakeAuthorizeNet::TRANSACTION_KEY.'</transactionKey></merchantAuthentication></getMerchantDetailsRequest>');
    });
})->with([
    'sandbox' => ['sandbox', 'https://apitest.authorize.net/xml/v1/request.api'],
    'production' => ['production', 'https://api.authorize.net/xml/v1/request.api'],
    'production, however it is written' => [' Production ', 'https://api.authorize.net/xml/v1/request.api'],
]);

it('asks nothing until it is connected, and says which settings are missing', function (array $connection, string $message) {
    $authorizeNet = FakeAuthorizeNet::install();
    FakeAuthorizeNet::connect(...$connection);

    expect(fn () => app(ApiClient::class)->ask('getMerchantDetailsRequest'))->toThrow(GatewayUnavailableException::class, $message);

    expect($authorizeNet->sent())->toBe([]);
})->with([
    'no login' => [
        ['loginId' => ''],
        'Authorize.net is not connected yet. Set AUTHORIZE_NET_LOGIN_ID and AUTHORIZE_NET_TRANSACTION_KEY in the environment.',
    ],
    'no transaction key' => [
        ['transactionKey' => '  '],
        'Authorize.net is not connected yet. Set AUTHORIZE_NET_LOGIN_ID and AUTHORIZE_NET_TRANSACTION_KEY in the environment.',
    ],
    'an environment Authorize.net does not have' => [
        ['environment' => 'live'],
        'AUTHORIZE_NET_ENVIRONMENT must be "production" or "sandbox".',
    ],
]);

it('never repeats a credential in a failure, whatever Authorize.net says', function (string $said, string $message) {
    FakeAuthorizeNet::install()->refuse('getMerchantDetailsRequest', 'E00001', $said);

    expect(fn () => app(ApiClient::class)->ask('getMerchantDetailsRequest'))->toThrow(GatewayUnavailableException::class, $message);
})->with([
    'the transaction key' => [
        'An error occurred while processing '.FakeAuthorizeNet::TRANSACTION_KEY.'.',
        'Authorize.net refused the request (E00001).',
    ],
    'the signature key' => [
        'Unexpected value '.FakeAuthorizeNet::SIGNATURE_KEY,
        'Authorize.net refused the request (E00001).',
    ],
    'its own words, on one line' => [
        "An error occurred\r\n  during processing. Please try again.",
        'Authorize.net refused the request: An error occurred during processing. Please try again (E00001).',
    ],
    'nothing' => [
        '',
        'Authorize.net refused the request (E00001).',
    ],
]);

it('tells wrong credentials from an account that may not do what was asked', function (string $code, string $said, string $message) {
    FakeAuthorizeNet::install()->refuse('getTransactionDetailsRequest', $code, $said);

    expect(fn () => app(ApiClient::class)->ask('getTransactionDetailsRequest', ['transId' => '60123456789']))
        ->toThrow(GatewayUnavailableException::class, $message);
})->with([
    'a transaction key that is not valid' => [
        'E00005',
        'The transaction key or API key is invalid or not present.',
        'Authorize.net did not accept the API Login ID and Transaction Key. Check AUTHORIZE_NET_LOGIN_ID, AUTHORIZE_NET_TRANSACTION_KEY, and AUTHORIZE_NET_ENVIRONMENT.',
    ],
    'an account that is not active' => [
        'E00008',
        'User authentication failed. The account or API user is inactive.',
        'Authorize.net says this account, or its API user, is not active (E00008). Check the account at Authorize.net.',
    ],
    'an account in Test Mode' => [
        'E00009',
        'The payment gateway account is in Test Mode. The request cannot be processed.',
        'Authorize.net says this account is in Test Mode, so it cannot do what was asked (E00009). Turn Test Mode off at Authorize.net.',
    ],
    'an account without permission for the request' => [
        'E00011',
        'Access denied. You do not have the appropriate permissions.',
        'Authorize.net says this account does not have permission for what was asked (E00011). Check what the account is allowed at Authorize.net.',
    ],
]);

it('gives back a refusal that has a meaning of its own, for the caller to read', function () {
    FakeAuthorizeNet::install()->refuse('createCustomerProfileFromTransactionRequest', 'E00039', 'A duplicate record with ID 39931060 already exists.');

    $reply = app(ApiClient::class)->send('createCustomerProfileFromTransactionRequest', ['transId' => '60123456789']);

    expect($reply->isOk())->toBeFalse()
        ->and($reply->refusedAs('E00039'))->toBeTrue()
        ->and($reply->refusedAs('E00040', 'E00012'))->toBeFalse()
        ->and($reply->message())->toBe('A duplicate record with ID 39931060 already exists.');
});

it('reads an answer whatever namespace it declares, as text', function () {
    $reply = Reply::read("\xEF\xBB\xBF".'<?xml version="1.0" encoding="utf-8"?>
        <getTransactionDetailsResponse xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
            <messages><resultCode>Ok</resultCode><message><code>I00001</code><text>Successful.</text></message></messages>
            <transaction><transId>60123456789</transId><authAmount>1234567.89</authAmount><settleAmount> 0.10 </settleAmount><order><description>Tom &amp; Jerry &lt;3</description></order><note/></transaction>
            <ids><id>1</id><id> 2 </id><id></id><id>3</id></ids>
        </getTransactionDetailsResponse>');

    expect($reply?->name())->toBe('getTransactionDetailsResponse')
        ->and($reply->isOk())->toBeTrue()
        ->and($reply->code())->toBe('I00001')
        ->and($reply->text('transaction.authAmount'))->toBe('1234567.89')
        ->and($reply->text('transaction.settleAmount'))->toBe('0.10')
        ->and($reply->text('transaction.order.description'))->toBe('Tom & Jerry <3')
        ->and($reply->text('transaction.note'))->toBeNull()
        ->and($reply->has('transaction.note'))->toBeTrue()
        ->and($reply->has('transaction.payment.creditCard'))->toBeFalse()
        ->and($reply->texts('ids.id'))->toBe(['1', '2', '3'])
        ->and($reply->texts('nothing.here'))->toBe([]);
});

it('reads no answer that is not XML, or that declares a document type', function (string $answer) {
    expect(Reply::read($answer))->toBeNull();
})->with([
    'nothing' => [''],
    'a page of HTML' => ['<html><body><h1>502 Bad Gateway</h1></body>'],
    'JSON' => ['{"messages":{"resultCode":"Ok"}}'],
    'an entity that names a file' => ['<?xml version="1.0"?><!DOCTYPE r [<!ENTITY e SYSTEM "file:///etc/hostname">]><r><messages><resultCode>&e;</resultCode></messages></r>'],
    'an entity that grows' => ['<?xml version="1.0"?><!DOCTYPE r [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;">]><r>&b;</r>'],
]);

it('turns an answer it cannot use into words that are safe to show', function (Closure $arrange, string $message) {
    $arrange(FakeAuthorizeNet::install());

    expect(fn () => app(ApiClient::class)->ask('getMerchantDetailsRequest'))->toThrow(GatewayUnavailableException::class, $message);
})->with([
    'a page of HTML' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->respondWithText('getMerchantDetailsRequest', '<html><body>Bad gateway</body>'),
        'Authorize.net sent an answer that could not be read. Try again shortly.',
    ],
    'an HTTP error' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->failWith(503),
        'Authorize.net answered with an error (HTTP 503). Try again shortly.',
    ],
    'no connection' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->goOffline(),
        'Authorize.net could not be reached. Try again shortly.',
    ],
    'credentials that are not accepted' => [
        fn () => FakeAuthorizeNet::connect(loginId: 'another-login-id'),
        'Authorize.net did not accept the API Login ID and Transaction Key. Check AUTHORIZE_NET_LOGIN_ID, AUTHORIZE_NET_TRANSACTION_KEY, and AUTHORIZE_NET_ENVIRONMENT.',
    ],
]);
