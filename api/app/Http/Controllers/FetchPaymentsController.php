<?php

namespace App\Http\Controllers;

use App\Events\PaymentUpdateReceived;
use App\Jobs\FetchRankingsJob;
use App\Models\Payment;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Artisan;
use DB;
use Log;
use DateTime;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class FetchPaymentsController extends Controller
{
    /** Columns every row is read from. Gender is optional: older exports did not have it. */
    const REQUIRED_COLUMNS = [
        'URN', 'Firstname', 'Lastname', 'DateofBirth', 'Amount', 'PaymentStatus',
        'PaymentMethod', 'DatePaid', 'Reference', 'Email', 'MembershipType',
    ];

    /** Old export column name => the name used now. */
    const COLUMN_ALIASES = [
        'DOB' => 'DateofBirth',
    ];

    private $client;

    public function __construct()
    {
        $this->client = new GuzzleClient([
            'cookies' => true,
        ]);
    }

    /**
     * @OA\Get(
     *   tags={"Fetch"},
     *   path="/payments/fetch",
     *   summary="Fetch membership payments and store any new or changed records (counts only)",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="How many payments were in the export and how many were stored"),
     *   @OA\Response(response=403, description="Forbidden"),
     * )
     */
    public function fetchPaymentsRequest()
    {
        // Returned by hand: this app's exception handler turns abort(403) into a 500.
        if (!Gate::allows('athletes:admin')) {
            return response()->json(['error' => 'forbidden', 'message' => 'You do not have permission to do this.'], 403);
        }

        return response()->json($this->fetchPayments());
    }

    /**
     * Downloads the payments export and stores it. Returns counts only: the rows hold
     * members' emails and dates of birth, so they must never be handed back to a caller.
     *
     * @return array{total: int, saved: int, failed: int}
     */
    public function fetchPayments()
    {
        Log::info('fetchPayments executed');

        $fetchUrl = env('MYATHLETICS_PORTAL_BASE_URL') . env('MYATHLETICS_PORTAL_LOGIN_URL');

        $loginPost = $this->client->post($fetchUrl, array(
            'form_params' => [
                'Username' => env('MYATHLETICS_PORTAL_USERNAME'),
                'Password' => env('MYATHLETICS_PORTAL_PASSWORD'),
            ]
        ));

        $membershipPaymentsResponse = $this->client->post(env('MYATHLETICS_PORTAL_BASE_URL') . env('MYATHLETICS_PORTAL_EXPORT_MEMBERSHIP_PAYMENTS_URL'));

        $csv = $membershipPaymentsResponse->getBody();

        // Local debug to avoid fetch each time
        // $filename = './membership-payments.csv';
        // $csv = fread(fopen($filename, 'r'), filesize($filename));

        $membershipPayments = $this->parseCsv($csv);

        if (!count($membershipPayments)) {
            Log::info('No payments found');
        } else {
            Log::info('Payments found', [ 'total' => count($membershipPayments)]);
        }

        $saved = 0;
        $failed = 0;

        foreach ($membershipPayments as $membershipPayment) {
            // One bad row must never stop the rest of the feed being stored.
            try {
                $existingPayment = Payment::where('urn', $membershipPayment['URN'])->first();

                if ($existingPayment) {
                    if ($existingPayment->paymentStatus !== $membershipPayment['PaymentStatus']) {
                        Log::info('Payment status changed', [
                            'urn' => $membershipPayment['URN'],
                            'firstName' => $membershipPayment['Firstname'],
                            'lastName' => $membershipPayment['Lastname'],
                            'previousPaymentStatus' => $existingPayment->paymentStatus,
                            'newPaymentStatus' =>$membershipPayment['PaymentStatus']
                        ]);
                    }
                } else {
                    Log::info('New payment record found', [
                        'urn' => $membershipPayment['URN'],
                        'firstName' => $membershipPayment['Firstname'],
                        'lastName' => $membershipPayment['Lastname'],
                        'newPaymentStatus' =>$membershipPayment['PaymentStatus']
                    ]);

                    // Eventually move event to fire here to trigger only when new payments are found to limit events
                }

                $payment = Payment::updateOrCreate([
                    'urn' => $membershipPayment['URN'],
                ], [
                    'firstname' => $membershipPayment['Firstname'],
                    'lastname' => $membershipPayment['Lastname'],
                    'dob' => $this->convertDate($membershipPayment['DateofBirth']),
                    'amount' => $membershipPayment['Amount'],
                    'paymentStatus' => $membershipPayment['PaymentStatus'],
                    'email' => $membershipPayment['Email'],
                    'paymentType' => 'Membership',
                    'reference' => $membershipPayment['Reference'],
                    'paymentMethod' => $membershipPayment['PaymentMethod'],
                    'datePaid' => $membershipPayment['DatePaid'] ? $this->convertDate($membershipPayment['DatePaid']) : null,
                    'membershipType' => $membershipPayment['MembershipType'],
                ]);

                // Fire event here so we can store all currently unknown athletes in the athletes table
                Event::dispatch(new PaymentUpdateReceived($payment, $this->convertGender($membershipPayment['Gender'] ?? null)));

                $saved++;
            } catch (\Throwable $e) {
                $failed++;

                // A warning per row: the error level goes to the Slack errors channel, so a
                // whole bad feed would post hundreds of messages every run.
                Log::warning('Failed to store payment', [
                    'urn' => $membershipPayment['URN'] ?? null,
                    'reference' => $membershipPayment['Reference'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('Payments stored', ['saved' => $saved, 'failed' => $failed, 'total' => count($membershipPayments)]);

        if ($failed) {
            Log::error('Some payments could not be stored', ['failed' => $failed, 'total' => count($membershipPayments)]);
        }

        return ['total' => count($membershipPayments), 'saved' => $saved, 'failed' => $failed];
    }

    private function parseCsv($csv) {
        // The escape argument is passed explicitly (its old default) because PHP 8.4 deprecates leaving it out.
        $csvRows = str_getcsv($csv, "\n", '"', '\\');

        $csvArray = array_map(fn ($row) => str_getcsv($row, ',', '"', '\\'), $csvRows);

        $csvHeaders = $this->normaliseHeaders(array_shift($csvArray) ?? []);

        // If the portal renames or drops a column, say so once rather than failing on every row.
        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, $csvHeaders));

        if ($missing) {
            throw new \RuntimeException(
                'The payments CSV is missing the column(s) ' . implode(', ', $missing)
                . '. Columns found: ' . implode(', ', $csvHeaders) . '.'
            );
        }

        $payments = [];

        foreach ($csvArray as $index => $row) {
            // Skip blank lines and any row whose columns don't line up with the header.
            if ($row === [null] || $row === ['']) {
                continue;
            }

            if (count($row) !== count($csvHeaders)) {
                Log::warning('Skipping malformed payments CSV row', ['line' => $index + 2, 'columns' => count($row), 'expected' => count($csvHeaders)]);
                continue;
            }

            $payments[] = array_combine($csvHeaders, $row);
        }

        return $payments;
    }

    /** Trim the names (and a byte order mark on the first) and apply the old-name aliases. */
    private function normaliseHeaders(array $headers): array
    {
        return array_map(function ($header) {
            $header = trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $header));

            return self::COLUMN_ALIASES[$header] ?? $header;
        }, $headers);
    }

    /** The feed says Male or Female; athletes use M and W. Anything else is left unknown. */
    private function convertGender($gender): ?string
    {
        switch (strtolower(trim((string) $gender))) {
            case 'male':
                return 'M';
            case 'female':
                return 'W';
            default:
                return null;
        }
    }

    private function convertDate($date) {
        return implode("-", array_reverse(explode("/", $date)));
    }
}
