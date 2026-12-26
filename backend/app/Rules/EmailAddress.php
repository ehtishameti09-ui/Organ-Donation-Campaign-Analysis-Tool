<?php

namespace App\Rules;

/** The email rules for every form that creates an account. */
class EmailAddress
{
    public static function rules(int $max = 191): array
    {
        return ['string', 'email:rfc,strict', "max:{$max}", 'regex:/^[A-Za-z0-9._%+\-]+@(?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,24}$/D'];
    }
}
