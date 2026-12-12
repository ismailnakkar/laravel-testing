<?php

namespace App\Http\Controllers;

class HomeController
{
    public const string SAVED = 'members/links.title';

    /** @return list<string> */
    public function __invoke(): array
    {
        return [
            __('general.welcome', ['name' => 'Ann']),
            trans_choice('general.apples', 3),
            __('shop::mail.greeting', ['name' => 'Ann']),
            __('shop::mail.farewell'),
            __('validation.accepted', ['attribute' => 'terms']),
        ];
    }
}
