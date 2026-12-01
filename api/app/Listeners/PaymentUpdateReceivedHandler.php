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
     * name, date of birth and (in newer exports) gender, so when its URN has no
     * athlete yet we create one. Gender is null if the feed does not give one.
     *
     * An existing athlete is left as it is: the membership list and registrations
     * are the better source for the details of the people in them. The one thing
     * filled in is a missing gender, never replacing one that is already set.
     *
     * @param  PaymentUpdateReceived  $event
     * @return void
     */
    public function handle(PaymentUpdateReceived $event)
    {
        $payment = $event->payment;

        $existing = Athlete::where('urn', $payment->urn)->first();

        if ($existing) {
            if ($event->gender && !$existing->gender) {
                $existing->gender = $event->gender;
                $existing->save();

                Log::info('Set athlete gender from payment', ['athleteId' => $existing->id, 'urn' => $payment->urn]);
            }

            return;
        }

        $athlete = Athlete::create([
            'urn' => $payment->urn,
            'athlete_id' => null,
            'first_name' => trim($payment->firstname),
            'last_name' => trim($payment->lastname),
            'gender' => $event->gender,
            'dob' => $payment->dob,
        ]);

        Log::info('Created athlete from payment', ['athleteId' => $athlete->id, 'urn' => $payment->urn]);
    }
}
