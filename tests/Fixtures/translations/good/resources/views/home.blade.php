<p>@lang('general.terms', ['url' => '/terms'])</p>
<p>{{ __('general.nested.deep') }} {{ trans_choice('general.none', 0) }}</p>
<ul>@foreach (__('general.features') as $feature)<li>{{ $feature }}</li>@endforeach</ul>
<title>{{ __('general.title', ['site' => 'Shop']) }}</title>
<p>{{ trans_choice('general.left', 2) }} {{ trans_choice('general.credit', 3) }}</p>
