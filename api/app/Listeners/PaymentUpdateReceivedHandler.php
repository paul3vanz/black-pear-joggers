<?php

namespace App\Listeners;

use Log;
use App\Events\PaymentUpdateReceived;
use App\Models\Athlete;

class PaymentUpdateReceivedHandler
{
    /**
     * Handle the event.
     *
     * Some members (social members, for example) are not in the England Athletics
     * membership list, so they never become an athlete that way and cannot link
     * their membership on the website or in the app. A payment carries their URN,
     * name and date of birth, so when its URN has no athlete yet we create one.
     * The payment feed has no gender, so that stays null until it is set another way.
     *
     * An existing athlete is never changed here: the membership list and
     * registrations are the better source for the details of the people in them.
     *
     * @param  PaymentUpdateReceived  $event
     * @return void
     */
    public function handle(PaymentUpdateReceived $event)
    {
        $payment = $event->payment;

        if (Athlete::where('urn', $payment->urn)->exists()) {
            return;
        }

        $athlete = Athlete::create([
            'urn' => $payment->urn,
            'athlete_id' => null,
            'first_name' => trim($payment->firstname),
            'last_name' => trim($payment->lastname),
            'gender' => null,
            'dob' => $payment->dob,
        ]);

        Log::info('Created athlete from payment', ['athleteId' => $athlete->id, 'urn' => $payment->urn]);
    }
}
