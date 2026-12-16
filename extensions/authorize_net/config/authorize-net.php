<?php

declare(strict_types=1);

return [

    /*
     * The API Login ID, the Transaction Key, and the Signature Key of the
     * Authorize.net account, from Account > Settings > API Credentials &
     * Keys. They are read from the environment and stored nowhere.
     */
    'login_id' => env('AUTHORIZE_NET_LOGIN_ID'),
    'transaction_key' => env('AUTHORIZE_NET_TRANSACTION_KEY'),
    'signature_key' => env('AUTHORIZE_NET_SIGNATURE_KEY'),

    /*
     * Which of Authorize.net's two systems the account belongs to:
     * "production", or "sandbox" for a developer account that moves no
     * money.
     */
    'environment' => env('AUTHORIZE_NET_ENVIRONMENT', 'production'),

    /*
     * What the account pays for a card payment, for a donor who offers to
     * cover it: 290 is 2.9%, and 30 is 30 cents.
     */
    'fee_basis_points' => env('AUTHORIZE_NET_FEE_BASIS_POINTS', 290),
    'fee_fixed_cents' => env('AUTHORIZE_NET_FEE_FIXED_CENTS', 30),

    /*
     * How long one request to Authorize.net may take, in seconds, and how
     * long it may wait to connect.
     */
    'timeout' => 20,
    'connect_timeout' => 5,

    /*
     * How many days a checkout that was never paid is kept. Authorize.net
     * can hold a payment for review for 30 days, and the checkout has to be
     * there when the payment is released.
     */
    'prune_after_days' => 45,

];
