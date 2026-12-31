<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Controllers
|--------------------------------------------------------------------------
*/

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\FundingController;
use App\Http\Controllers\Api\V1\WalletDepositController;
use App\Http\Controllers\Api\V1\CinetPayController;
use App\Http\Controllers\Api\V1\TransactionController;
use App\Http\Controllers\Api\V1\TransferController;
use App\Http\Controllers\Api\V1\WalletTransferController;
use App\Http\Controllers\Api\V1\OfficeTransferController;

use App\Http\Controllers\Office\AuthController as OfficeAuthController;
use App\Http\Controllers\Office\DashboardController as OfficeDashboardController;
use App\Http\Controllers\Office\TransferController as OfficeTransferControllerForStaff;

use App\Http\Controllers\Api\V1\BeneficiaryController;
use App\Http\Controllers\Api\V1\DataController;
use App\Http\Controllers\Api\V1\AirtimeController;
use App\Http\Controllers\Api\V1\CardController;
use App\Http\Controllers\Api\V1\ExchangeRateController;
use App\Http\Controllers\Api\V1\KycController;
use App\Http\Controllers\Api\V1\OtpController;
use App\Http\Controllers\Api\V1\PasswordController;
use App\Http\Controllers\Api\V1\PinController;
use App\Http\Controllers\Api\V1\VoucherController;


/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
*/

require __DIR__.'/api/admin.php';


/*
|--------------------------------------------------------------------------
| Test Route
|--------------------------------------------------------------------------
*/

Route::get('/test', function () {
    return response()->json([
        'success' => true,
        'message' => 'Tunko API is working',
    ]);
});


/*
|--------------------------------------------------------------------------
| API V1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    Route::get('/public/rates', [ExchangeRateController::class, 'publicIndex'])->middleware('throttle:60,1');

    /*
    |--------------------------------------------------------------------------
    | Office Authentication
    |--------------------------------------------------------------------------
    */

    Route::prefix('office')->group(function () {

        Route::post('/login', [
            OfficeAuthController::class,
            'login',
        ]);

        Route::middleware([
            'auth:sanctum',
            'office.staff',
        ])->group(function () {

            Route::post('/logout', [
                OfficeAuthController::class,
                'logout',
            ]);

            Route::get('/profile', [
                OfficeAuthController::class,
                'profile',
            ]);

            Route::get('/dashboard', [
                OfficeDashboardController::class,
                'index',
            ]);

            Route::get('/transfers', [
                OfficeTransferControllerForStaff::class,
                'index',
            ]);

            Route::get('/transfers/{officeTransfer}', [
                OfficeTransferControllerForStaff::class,
                'show',
            ]);

            Route::patch('/transfers/{officeTransfer}/status', [
                OfficeTransferControllerForStaff::class,
                'updateStatus',
            ]);
        });
    });


    /*
    |--------------------------------------------------------------------------
    | Authentication - Public
    |--------------------------------------------------------------------------
    */

    Route::post('/register', [
        AuthController::class,
        'register',
    ]);

    Route::post('/login', [
        AuthController::class,
        'login',
    ]);

    Route::post('/password/forgot', [
        PasswordController::class,
        'forgot',
    ])->middleware('throttle:10,1');

    Route::post('/password/reset', [
        PasswordController::class,
        'reset',
    ])->middleware('throttle:10,1');

    // Provider callbacks are public; the payment service authenticates them by
    // querying CinetPay's server-side status API before any wallet credit.
    Route::post('/webhooks/cinetpay', [CinetPayController::class, 'webhook'])->middleware('throttle:30,1');


    /*
    |--------------------------------------------------------------------------
    | Protected Routes
    |--------------------------------------------------------------------------
    */

    Route::middleware('auth:sanctum')->group(function () {

        /*
        |--------------------------------------------------------------------------
        | Authentication
        |--------------------------------------------------------------------------
        */

        Route::get('/me', [
            AuthController::class,
            'me',
        ]);

        Route::post('/logout', [
            AuthController::class,
            'logout',
        ]);


        /*
        |--------------------------------------------------------------------------
        | Dashboard
        |--------------------------------------------------------------------------
        */

        Route::get('/dashboard', [
            DashboardController::class,
            'index',
        ])->middleware('phone.verified');


        /*
        |--------------------------------------------------------------------------
        | Profile
        |--------------------------------------------------------------------------
        */

        Route::get('/profile', [
            ProfileController::class,
            'show',
        ]);

        Route::put('/profile', [
            ProfileController::class,
            'update',
        ]);


        /*
        |--------------------------------------------------------------------------
        | Wallet
        |--------------------------------------------------------------------------
        */

        Route::prefix('wallet')->group(function () {

            /*
            |--------------------------------------------------------------------------
            | Wallet Details
            |--------------------------------------------------------------------------
            */

            Route::get('/', [
                WalletController::class,
                'show',
            ]);

            Route::get('/balance', [
                WalletController::class,
                'balance',
            ]);

            Route::get('/summary', [
                WalletController::class,
                'summary',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Wallet Operations
            |--------------------------------------------------------------------------
            */

            Route::post('/fund', [
                FundingController::class,
                'fund',
            ])->middleware('phone.verified');

            Route::post('/deposit', [
                WalletController::class,
                'deposit',
            ])->middleware('phone.verified');

            Route::post('/transfer', [
                TransferController::class,
                'transfer',
            ])->middleware('phone.verified');


            /*
            |--------------------------------------------------------------------------
            | Manual Deposit
            |--------------------------------------------------------------------------
            */

            Route::post('/deposit/request', [
                WalletDepositController::class,
                'requestDeposit',
            ])->middleware('phone.verified');


            /*
            |--------------------------------------------------------------------------
            | CinetPay Deposit
            |--------------------------------------------------------------------------
            */

            Route::post('/deposit/initialize', [
                CinetPayController::class,
                'initialize',
            ])->middleware('phone.verified');

            Route::post('/deposit/verify', [
                CinetPayController::class,
                'verify',
            ])->middleware('phone.verified');
        });


        /*
        |--------------------------------------------------------------------------
        | CinetPay Webhook
        |--------------------------------------------------------------------------
        |
        | Provider webhook does not use auth middleware.
        |
        */

        /*
        |--------------------------------------------------------------------------
        | Reloadly Test
        |--------------------------------------------------------------------------
        */

        if (app()->environment(['local', 'testing'])) {
            Route::get('/reloadly-test', fn () => response()->json([
                'success' => false,
                'message' => 'Diagnostic calls are disabled; use mocked provider tests.',
            ], 404))->middleware('admin.only');
        }


        /*
        |--------------------------------------------------------------------------
        | Transactions
        |--------------------------------------------------------------------------
        */

        Route::prefix('transactions')->group(function () {

            Route::get('/', [
                TransactionController::class,
                'index',
            ]);

            Route::get('/receipt/{reference}', [
                TransactionController::class,
                'receipt',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | Data - Reloadly
        |--------------------------------------------------------------------------
        */

        Route::prefix('data')->group(function () {

            /*
            |--------------------------------------------------------------------------
            | Countries
            |--------------------------------------------------------------------------
            */

            Route::get('/countries', [
                DataController::class,
                'countries',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Networks
            |--------------------------------------------------------------------------
            */

            Route::get('/networks/{country}', [
                DataController::class,
                'networks',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Bundles
            |--------------------------------------------------------------------------
            */

            Route::get('/bundles/{network}', [
                DataController::class,
                'bundles',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Quote
            |--------------------------------------------------------------------------
            */

            Route::post('/quote', [
                DataController::class,
                'quote',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Purchase
            |--------------------------------------------------------------------------
            */

            Route::post('/purchase', [
                DataController::class,
                'purchase',
            ])->middleware('phone.verified');


            /*
            |--------------------------------------------------------------------------
            | History
            |--------------------------------------------------------------------------
            */

            Route::get('/history', [
                DataController::class,
                'history',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Receipt
            |--------------------------------------------------------------------------
            */

            Route::get('/receipt/{reference}', [
                DataController::class,
                'receipt',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Beneficiaries
            |--------------------------------------------------------------------------
            */

            Route::get('/beneficiaries', [
                DataController::class,
                'beneficiaries',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | International Transfer
        |--------------------------------------------------------------------------
        */

        Route::prefix('transfer')->group(function () {

            Route::get('/countries', [
                TransferController::class,
                'countries',
            ]);

            Route::get('/recipients', [
                TransferController::class,
                'recipients',
            ]);

            Route::post('/search', [
                TransferController::class,
                'searchRecipient',
            ]);

            Route::post('/verify', [
                TransferController::class,
                'verify',
            ]);

            Route::post('/quote', [
                TransferController::class,
                'quote',
            ]);

            Route::post('/send', [
                TransferController::class,
                'transfer',
            ])->middleware('phone.verified');

            Route::get('/history', [
                TransferController::class,
                'history',
            ]);

            Route::get('/receipt/{reference}', [
                TransferController::class,
                'receipt',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | Wallet Transfer
        |--------------------------------------------------------------------------
        */

        Route::get('/transfer-attempts/{kind}/{key}', [\App\Http\Controllers\Api\V1\TransferAttemptController::class, 'show'])
            ->whereIn('kind', ['wallet', 'office'])
            ->whereUuid('key');
        Route::prefix('wallet-transfer')->group(function () {

            /*
            |--------------------------------------------------------------------------
            | Verify
            |--------------------------------------------------------------------------
            */

            Route::post('/verify', [
                WalletTransferController::class,
                'verify',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Quote
            |--------------------------------------------------------------------------
            */

            Route::post('/quote', [
                WalletTransferController::class,
                'quote',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Send
            |--------------------------------------------------------------------------
            */

            Route::post('/send', [
                WalletTransferController::class,
                'send',
            ])->middleware('phone.verified');


            /*
            |--------------------------------------------------------------------------
            | History
            |--------------------------------------------------------------------------
            */

            Route::get('/history', [
                WalletTransferController::class,
                'history',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Receipt
            |--------------------------------------------------------------------------
            */

            Route::get('/receipt/{reference}', [
                WalletTransferController::class,
                'receipt',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Beneficiaries
            |--------------------------------------------------------------------------
            */

            Route::get('/beneficiaries', [
                WalletTransferController::class,
                'beneficiaries',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | Office Transfer
        |--------------------------------------------------------------------------
        |
        | Cash transfer between Tunko offices.
        |
        */

        Route::prefix('office-transfers')->group(function () {

            /*
            |--------------------------------------------------------------------------
            | Quote
            |--------------------------------------------------------------------------
            */

            Route::post('/quote', [
                OfficeTransferController::class,
                'quote',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Send
            |--------------------------------------------------------------------------
            */

            Route::post('/send', [
                OfficeTransferController::class,
                'send',
            ])->middleware('phone.verified');


            /*
            |--------------------------------------------------------------------------
            | History
            |--------------------------------------------------------------------------
            */

            Route::get('/history', [
                OfficeTransferController::class,
                'history',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Destinations
            |--------------------------------------------------------------------------
            */

            Route::get('/destinations', [
                OfficeTransferController::class,
                'destinations',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Receipt
            |--------------------------------------------------------------------------
            */

            Route::get('/receipt/{reference}', [
                OfficeTransferController::class,
                'receipt',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | Beneficiaries
        |--------------------------------------------------------------------------
        */

        Route::prefix('beneficiaries')->group(function () {

            Route::get('/', [
                BeneficiaryController::class,
                'index',
            ]);

            Route::post('/', [
                BeneficiaryController::class,
                'store',
            ]);

            Route::post('/verify', [
                BeneficiaryController::class,
                'verify',
            ]);

            Route::delete('/{beneficiary}', [
                BeneficiaryController::class,
                'destroy',
            ]);
        });

Route::prefix('kyc')->group(function () {

    Route::get('/document/{type}', [KycController::class, 'document'])->name('kyc.document');

    Route::post('/submit', [
        KycController::class,
        'submit',
    ]);

    Route::post('/upload-document', [
        KycController::class,
        'uploadDocument',
    ]);

    Route::post('/upload-selfie', [
        KycController::class,
        'uploadSelfie',
    ]);

    Route::post('/final-submit', [
        KycController::class,
        'finalSubmit',
    ]);

    Route::get('/status', [
        KycController::class,
        'status',
    ]);

});

        /*
        |--------------------------------------------------------------------------
        | Transaction PIN
        |--------------------------------------------------------------------------
        */

        Route::prefix('pin')->group(function () {

            Route::post('/create', [
                PinController::class,
                'create',
            ]);

            Route::post('/verify', [
                PinController::class,
                'verify',
            ]);

            Route::post('/change', [
                PinController::class,
                'change',
            ]);

            Route::post('/reset', [
                PinController::class,
                'reset',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | OTP
        |--------------------------------------------------------------------------
        */

        Route::prefix('otp')->group(function () {

            Route::post('/send', [
                OtpController::class,
                'send',
            ]);

            Route::post('/verify', [
                OtpController::class,
                'verify',
            ]);

            Route::post('/pin-reset/send', [OtpController::class, 'sendPinReset']);
            Route::post('/pin-reset/verify', [OtpController::class, 'verifyPinReset']);
        });


        /*
        |--------------------------------------------------------------------------
        | Password
        |--------------------------------------------------------------------------
        */

        Route::prefix('password')->group(function () {

            Route::post('/change', [
                PasswordController::class,
                'change',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | Cards
        |--------------------------------------------------------------------------
        */

        Route::prefix('cards')->group(function () {

            Route::get('/', [
                CardController::class,
                'index',
            ]);

            Route::post('/', [
                CardController::class,
                'store',
            ]);

            Route::delete('/{id}', [
                CardController::class,
                'destroy',
            ]);

            Route::post('/default/{id}', [
                CardController::class,
                'setDefault',
            ]);

            Route::post('/freeze/{id}', [
                CardController::class,
                'freeze',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | Airtime
        |--------------------------------------------------------------------------
        */

        Route::prefix('airtime')->group(function () {

            /*
            |--------------------------------------------------------------------------
            | Countries
            |--------------------------------------------------------------------------
            */

            Route::get('/countries', [
                AirtimeController::class,
                'countries',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Networks
            |--------------------------------------------------------------------------
            */

            Route::get('/networks/{country}', [
                AirtimeController::class,
                'networks',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Products
            |--------------------------------------------------------------------------
            */

            Route::get('/products/{network}', [
                AirtimeController::class,
                'products',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Quote
            |--------------------------------------------------------------------------
            */

            Route::post('/quote', [
                AirtimeController::class,
                'quote',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Purchase
            |--------------------------------------------------------------------------
            */

            Route::post('/purchase', [
                AirtimeController::class,
                'purchase',
            ])->middleware('phone.verified');


            /*
            |--------------------------------------------------------------------------
            | History
            |--------------------------------------------------------------------------
            */

            Route::get('/history', [
                AirtimeController::class,
                'history',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Receipt
            |--------------------------------------------------------------------------
            */

            Route::get('/receipt/{reference}', [
                AirtimeController::class,
                'receipt',
            ]);


            /*
            |--------------------------------------------------------------------------
            | Beneficiaries
            |--------------------------------------------------------------------------
            */

            Route::get('/beneficiaries', [
                AirtimeController::class,
                'beneficiaries',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | Exchange Rates
        |--------------------------------------------------------------------------
        */

        Route::get('/rates', [
            ExchangeRateController::class,
            'index',
        ]);
    });


    /*
    |--------------------------------------------------------------------------
    | Vouchers
    |--------------------------------------------------------------------------
    |
    | Physical airtime/data cards purchased by Tunko
    | and sold to customers.
    |
    */

    Route::prefix('vouchers')->group(function () {

        /*
        |--------------------------------------------------------------------------
        | Available Voucher Products
        |--------------------------------------------------------------------------
        |
        | Returns only products that have available
        | physical vouchers in inventory.
        |
        */

        Route::get('/products', [
            VoucherController::class,
            'products',
        ]);


        /*
        |--------------------------------------------------------------------------
        | Available Vouchers / Product Availability
        |--------------------------------------------------------------------------
        */

        Route::get('/availability', [
            VoucherController::class,
            'availability',
        ]);


        /*
        |--------------------------------------------------------------------------
        | Purchase Voucher
        |--------------------------------------------------------------------------
        |
        | Customer pays from Tunko wallet.
        | System selects an available voucher,
        | marks it SOLD and returns the voucher
        | reference/code to the customer.
        |
        */

        Route::post('/purchase', [
            VoucherController::class,
            'purchase',
        ])->middleware(['auth:sanctum', 'phone.verified']);


        /*
        |--------------------------------------------------------------------------
        | Purchase History
        |--------------------------------------------------------------------------
        */

        Route::get('/history', [
            VoucherController::class,
            'history',
        ])->middleware('auth:sanctum');


        /*
        |--------------------------------------------------------------------------
        | Receipt
        |--------------------------------------------------------------------------
        |
        | The PIN/code can be displayed here because
        | the controller will verify that the voucher
        | belongs to the authenticated customer.
        |
        */

        Route::get('/receipt/{reference}', [
            VoucherController::class,
            'receipt',
        ])->middleware('auth:sanctum');
    });
});
