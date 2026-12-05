@extends('layouts.app')

@section('title', __('More').' · '.config('app.name'))

@section('content')
    @php
        $icon = fn (string $path) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
        $groups = [
            'realm' => __('This realm'),
            'admin' => __('Admin'),
            'account' => __('Account'),
        ];
    @endphp
    <x-page :title="__('More')" narrow>
        <div class="menu">
            @foreach ($groups as $name => $heading)
                @php($items = array_values(array_filter($navigation[$name], fn (array $item) => ! $item['tab'])))
                @continue ($items === [])
                <section class="menu__group" aria-labelledby="menu-{{ $name }}">
                    <h2 class="menu__heading" id="menu-{{ $name }}">{{ $heading }}</h2>
                    <ul class="menu__list">
                        @foreach ($items as $item)
                            <li>
                                <a class="menu__item" href="{{ route($item['route']) }}">
                                    {!! $icon($item['icon']) !!}
                                    <span>{{ $item['label'] }}</span>
                                    @if ($item['badge'] > 0)
                                        <span class="shell__badge">{{ $item['badge'] }}</span>
                                    @endif
                                </a>
                            </li>
                        @endforeach
                        @if ($name === 'account')
                            <li>
                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button class="menu__item menu__button" type="submit">{{ __('Sign out') }}</button>
                                </form>
                            </li>
                        @endif
                    </ul>
                </section>
            @endforeach
        </div>
        <!-- /menu -->
    </x-page>
@endsection
