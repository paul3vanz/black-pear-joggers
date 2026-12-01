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

    /** Stores a payment the way FetchPaymentsController does, then fires the same event. */
    private function receivePayment(array $overrides = []): Payment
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

        Event::dispatch(new PaymentUpdateReceived($payment));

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

    public function testAPaidSocialMemberCanLinkInTheApp()
    {
        $this->receivePayment(['urn' => 3755708, 'dob' => '1975-03-04']);

        [$status, $body] = $this->link('google-oauth2|social', 3755708, '1975-03-04');

        $this->assertSame(200, $status);
        $this->assertSame('active', $body['status']);
        $this->assertSame(1, DB::table('member_logins')->count());
    }
}
