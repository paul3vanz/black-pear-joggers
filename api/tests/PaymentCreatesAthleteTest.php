<?php

use App\Events\PaymentUpdateReceived;
use App\Models\Athlete;
use App\Models\Payment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * A payment whose URN has no athlete creates one, so social members (who are not in the
 * England Athletics membership list) can still link their membership in the app.
 */
class PaymentCreatesAthleteTest extends AppApiTestCase
{
    protected function createBaseTables(): void
    {
        parent::createBaseTables();

        // The real athletes table allows a null gender and the feed has no gender.
        Schema::drop('athletes');
        Schema::create('athletes', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->integer('urn');
            $table->integer('athlete_id')->nullable();
            $table->string('po10_guid')->nullable();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('gender')->nullable();
            $table->date('dob');
            $table->timestamps();
        });

        // The full payments table, as FetchPaymentsController writes it.
        Schema::drop('payments');
        Schema::create('payments', function (Blueprint $table) {
            $table->integer('urn');
            $table->string('firstname');
            $table->string('lastname');
            $table->date('dob');
            $table->float('amount');
            $table->string('paymentStatus');
            $table->string('email');
            $table->string('paymentType');
            $table->string('reference')->unique();
            $table->string('paymentMethod')->nullable();
            $table->date('datePaid')->nullable();
            $table->string('membershipType');
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updatedAt')->nullable();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The base test auth has no permissions; let a header supply them.
        $this->app['auth']->viaRequest('api', function ($request) {
            return $request->header('X-Test-Sub')
                ? [
                    'sub' => $request->header('X-Test-Sub'),
                    'permissions' => array_filter(explode(',', (string) $request->header('X-Test-Permissions'))),
                ]
                : null;
        });
    }

    /** GET as a signed-in user with the given permissions, or as nobody when $sub is null. */
    private function getAs(string $uri, ?string $sub, string $permissions = ''): array
    {
        $this->app['auth']->forgetGuards();

        $this->json('GET', $uri, [], $sub ? ['X-Test-Sub' => $sub, 'X-Test-Permissions' => $permissions] : []);

        return [$this->response->getStatusCode(), $this->response->getContent()];
    }

    /** Stores a payment the way FetchPaymentsController does, then fires the same event. */
    private function receivePayment(array $overrides = [], ?string $gender = null): Payment
    {
        $row = $overrides + [
            'firstname' => 'Sam',
            'lastname' => 'Social',
            'dob' => '1975-03-04',
            'amount' => 20,
            'paymentStatus' => 'Paid',
            'email' => 'sam@example.com',
            'paymentType' => 'Membership',
            'reference' => 'ref-1',
            'paymentMethod' => 'Stripe',
            'datePaid' => '2026-11-01',
            'membershipType' => 'basic',
        ];

        $payment = Payment::updateOrCreate(['urn' => $row['urn'] ?? 3755708], $row);

        Event::dispatch(new PaymentUpdateReceived($payment, $gender));

        return $payment;
    }

    public function testAPaymentWithNoAthleteCreatesOneWithNullGender()
    {
        $this->receivePayment(['urn' => 3755708, 'firstname' => ' Sam ']);

        $athlete = Athlete::where('urn', 3755708)->first();

        $this->assertNotNull($athlete);
        $this->assertSame('Sam', $athlete->first_name);
        $this->assertSame('Social', $athlete->last_name);
        $this->assertNull($athlete->gender);
        $this->assertNull($athlete->athlete_id);
        $this->assertSame('1975-03-04', substr($athlete->dob, 0, 10));
        $this->assertSame(1, Athlete::count());
    }

    public function testTheNewAthleteGetsTheGenderFromTheFeed()
    {
        $this->receivePayment(['urn' => 3755708], 'M');

        $this->assertSame('M', Athlete::where('urn', 3755708)->first()->gender);
    }

    public function testAnExistingAthleteWithNoGenderGetsOneFromThePayment()
    {
        $this->makeAthlete(['id' => 7, 'urn' => 3755708, 'gender' => null]);

        $this->receivePayment(['urn' => 3755708], 'W');

        $this->assertSame('W', Athlete::find(7)->gender);
    }

    public function testAnExistingGenderIsNeverReplaced()
    {
        $this->makeAthlete(['id' => 7, 'urn' => 3755708, 'gender' => 'M']);

        $this->receivePayment(['urn' => 3755708], 'W');

        $this->assertSame('M', Athlete::find(7)->gender);
    }

    public function testTheNewAthleteGetsTheUrnFromTheFeedNotTheInsertId()
    {
        // Burn some row ids so the last insert id and the URN can never agree by chance.
        $this->receivePayment(['urn' => 1111111, 'reference' => 'ref-a']);
        $this->receivePayment(['urn' => 2222222, 'reference' => 'ref-b']);

        $this->assertSame([1111111, 2222222], Athlete::orderBy('urn')->pluck('urn')->map(fn ($u) => (int) $u)->all());
    }

    public function testAnExistingAthleteIsLeftAlone()
    {
        $this->makeAthlete(['id' => 7, 'urn' => 3755708, 'first_name' => 'Samantha', 'gender' => 'W']);

        $this->receivePayment(['urn' => 3755708]);

        $this->assertSame(1, Athlete::count());
        $athlete = Athlete::find(7);
        $this->assertSame('Samantha', $athlete->first_name);
        $this->assertSame('W', $athlete->gender);
    }

    public function testReceivingTheSamePaymentAgainDoesNotDuplicateTheAthlete()
    {
        $this->receivePayment(['urn' => 3755708]);
        $this->receivePayment(['urn' => 3755708, 'paymentStatus' => 'Paid']);

        $this->assertSame(1, Athlete::count());
        $this->assertSame(1, Payment::count());
    }

    // ----- the feed itself: the CSV the portal exports, through FetchPaymentsController -----

    private const FEED_HEADER = 'URN,Title,Firstname,Lastname,DateofBirth,Gender,Amount,PaymentStatus,PaymentMethod,DatePaid,Reference,Email,MembershipType,Technical Officials Code of Conduct,Volunteer Code of Conduct,Senior Athletes Code of Conduct,Parent and Carer Code of Conduct,Children & Young People Code of Conduct,Coaches Code of Conduct,Club Welfare Officer Code of Conduct';

    private function feedRow(int $urn, string $gender = 'Male', ?string $reference = null, string $dob = '21/07/1984'): string
    {
        $reference = $reference ?? "pi_$urn";

        return "$urn,Mr,Sam,Social,$dob,$gender,32.50,Paid,Stripe,24/07/2026,$reference,sam$urn@example.com,BPJ affiliated membership (Jul-Mar),Accepted,Accepted,Accepted,Accepted,Accepted,Accepted,Accepted";
    }

    /** Runs the fetch against a pretend portal that logs in, then returns this CSV. */
    private function fetchFeed(string $csv): array
    {
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], 'logged in'),
            new \GuzzleHttp\Psr7\Response(200, [], $csv),
        ]);

        $controller = new \App\Http\Controllers\FetchPaymentsController();
        $client = new ReflectionProperty($controller, 'client');
        $client->setAccessible(true);
        $client->setValue($controller, new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($mock)]));

        return $controller->fetchPayments();
    }

    public function testTheCurrentExportStoresPaymentsAndCreatesAthletesWithGender()
    {
        $result = $this->fetchFeed(implode("\r\n", [
            self::FEED_HEADER,
            $this->feedRow(3755708, 'Male'),
            $this->feedRow(3755709, 'Female'),
            $this->feedRow(3755710, ''),
        ]) . "\r\n");

        // Counts only: the rows hold emails and dates of birth and are never handed back.
        $this->assertSame(['total' => 3, 'saved' => 3, 'failed' => 0], $result);
        $this->assertSame(3, Payment::count());
        $this->assertSame(
            [3755708 => 'M', 3755709 => 'W', 3755710 => null],
            Athlete::orderBy('urn')->get()->mapWithKeys(fn ($a) => [(int) $a->urn => $a->gender])->all()
        );
        $this->assertSame('1984-07-21', substr(Athlete::where('urn', 3755708)->first()->dob, 0, 10));
        $this->assertSame('2026-07-24', substr(Payment::find(3755708)->datePaid, 0, 10));
    }

    public function testTheOldDobColumnNameStillWorks()
    {
        $header = str_replace('DateofBirth', 'DOB', self::FEED_HEADER);

        $this->fetchFeed($header . "\n" . $this->feedRow(3755708) . "\n");

        $this->assertSame(1, Payment::count());
        $this->assertSame('1984-07-21', substr(Payment::find(3755708)->dob, 0, 10));
    }

    public function testAByteOrderMarkOnTheFirstColumnIsIgnored()
    {
        $this->fetchFeed("\xEF\xBB\xBF" . self::FEED_HEADER . "\n" . $this->feedRow(3755708) . "\n");

        $this->assertSame(1, Payment::count());
    }

    public function testAMissingColumnFailsOnceAndNamesIt()
    {
        $header = str_replace('DateofBirth,', '', self::FEED_HEADER);

        try {
            $this->fetchFeed($header . "\n" . $this->feedRow(3755708) . "\n");
            $this->fail('Expected the missing column to be reported');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('missing the column(s) DateofBirth', $e->getMessage());
            $this->assertStringContainsString('Columns found: URN, Title, Firstname', $e->getMessage());
        }

        $this->assertSame(0, Payment::count());
    }

    public function testOneBadRowDoesNotStopTheRestOfTheFeed()
    {
        // The second row reuses the first's Stripe reference, which the table does not allow.
        $this->fetchFeed(implode("\n", [
            self::FEED_HEADER,
            $this->feedRow(3755708, 'Male', 'pi_same'),
            $this->feedRow(3755709, 'Male', 'pi_same'),
            $this->feedRow(3755710, 'Female'),
        ]) . "\n");

        $this->assertSame([3755708, 3755710], Payment::orderBy('urn')->pluck('urn')->map(fn ($u) => (int) $u)->all());
    }

    // ----- the payments endpoints hold emails and dates of birth: admins only -----

    public function testPaymentsNeedASignedInUser()
    {
        $this->receivePayment(['urn' => 3755708]);

        [$status, $body] = $this->getAs('/payments', null);

        $this->assertSame(401, $status);
        $this->assertStringNotContainsString('sam@example.com', $body);
    }

    public function testPaymentsNeedTheAdminPermission()
    {
        $this->receivePayment(['urn' => 3755708]);

        foreach (['', 'members:read'] as $permissions) {
            [$status, $body] = $this->getAs('/payments', 'member|1', $permissions);

            $this->assertSame(403, $status);
            $this->assertStringNotContainsString('sam@example.com', $body);
        }
    }

    public function testAnAdminCanListPayments()
    {
        $this->receivePayment(['urn' => 3755708]);

        [$status, $body] = $this->getAs('/payments', 'admin|1', 'athletes:admin');

        $this->assertSame(200, $status);
        $this->assertSame(3755708, (int) json_decode($body, true)[0]['urn']);
    }

    public function testTheFetchRouteNeedsASignedInAdmin()
    {
        [$status] = $this->getAs('/payments/fetch', null);
        $this->assertSame(401, $status);

        [$status] = $this->getAs('/payments/fetch', 'member|1', 'members:read');
        $this->assertSame(403, $status);

        $this->assertSame(0, Payment::count());
    }

    public function testTheFetchRouteReturnsCountsNotTheRows()
    {
        // Make the route's controller use a pretend portal instead of the real one.
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], 'logged in'),
            new \GuzzleHttp\Psr7\Response(200, [], self::FEED_HEADER . "\n" . $this->feedRow(3755708) . "\n"),
        ]);
        $this->app->bind(\App\Http\Controllers\FetchPaymentsController::class, function () use ($mock) {
            $controller = new \App\Http\Controllers\FetchPaymentsController();
            $client = new ReflectionProperty($controller, 'client');
            $client->setAccessible(true);
            $client->setValue($controller, new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($mock)]));

            return $controller;
        });

        [$status, $body] = $this->getAs('/payments/fetch', 'admin|1', 'athletes:admin');

        $this->assertSame(200, $status);
        $this->assertSame(['total' => 1, 'saved' => 1, 'failed' => 0], json_decode($body, true));
        $this->assertStringNotContainsString('example.com', $body);
        $this->assertStringNotContainsString('1984', $body);
        $this->assertSame(1, Payment::count());
    }

    public function testAPaidSocialMemberCanLinkInTheApp()
    {
        $this->receivePayment(['urn' => 3755708, 'dob' => '1975-03-04']);

        [$status, $body] = $this->link('google-oauth2|social', 3755708, '1975-03-04');

        $this->assertSame(200, $status);
        $this->assertSame('active', $body['status']);
        $this->assertSame(1, DB::table('member_logins')->count());
    }
}
