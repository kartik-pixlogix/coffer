@php use App\Services\Reports\Exports\Pdf; $s = $statement; @endphp
@extends('exports.layout')

@section('content')
<table>
<tr><th>Capital account, {{ \Carbon\CarbonImmutable::parse($s['from'])->format('j M Y') }} to {{ \Carbon\CarbonImmutable::parse($s['to'])->format('j M Y') }}</th><th class="num"></th></tr>
<tr><td>Opening balance</td><td class="num m">{!! Pdf::money($s['opening']) !!}</td></tr>
<tr><td>Capital contributed</td><td class="num m">{!! Pdf::money($s['contributions']) !!}</td></tr>
<tr><td>Drawings</td><td class="num m">{!! Pdf::money(-$s['drawings']) !!}</td></tr>
<tr><td>Share of profit (year to date)</td><td class="num m">{!! Pdf::money($s['profit']) !!}</td></tr>
<tr class="total"><td>Closing balance</td><td class="num m">{!! Pdf::money($s['closing']) !!}</td></tr>
</table>

<table style="margin-top: 14px;">
<tr><th>Other balances</th><th class="num"></th></tr>
<tr><td>Loans you have made to the firm, still owed to you</td><td class="num m">{!! Pdf::money($s['loans']) !!}</td></tr>
@if ($s['side'] !== null)
<tr><td>{{ $s['side'] }}’s settlement position (+ is owed to the side, − owes)</td><td class="num m">{!! Pdf::money(-$s['settlement']) !!}</td></tr>
@endif
<tr><td>Equity share</td><td class="num m">{{ rtrim(rtrim(number_format($s['equityBps'] / 100, 2), '0'), '.') }}%</td></tr>
</table>

<p class="muted">Figures from {{ $s['company'] }}’s books on the last day of {{ $s['month'] }}: the same as its Capital accounts and Settlements pages. Profit for an open year can still change. Speak to your Admin about anything that looks wrong.</p>
@endsection
