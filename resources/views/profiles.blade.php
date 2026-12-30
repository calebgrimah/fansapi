<!doctype html>
<meta charset="utf-8">
<title>Profiles</title>
<style>
  body{font:14px system-ui;margin:2rem;color:#222} table{border-collapse:collapse;width:100%}
  th,td{border-bottom:1px solid #ddd;padding:.4rem .6rem;text-align:left} th{background:#f5f5f5}
  .bad{color:#b00020} .ok{color:#0a7d33} td.n{text-align:right;font-variant-numeric:tabular-nums}
</style>
<h1>Profiles</h1>
<form><input name="q" value="{{ $q }}" placeholder="search (Scout)"> <button>Search</button></form>
<p>last success = last <em>validated</em> refresh · last attempt = any attempt · failure = last failure detail</p>
<table>
  <tr><th>username</th><th>name</th><th>account</th><th>likes</th><th>posts</th><th>rev</th><th>last success</th><th>last attempt</th><th>last failure</th><th>next refresh</th></tr>
  @foreach ($profiles as $p)
    <tr>
      <td>{{ $p->username }}@if($p->is_verified) ✓@endif</td>
      <td title="{{ $p->about }}">{{ $p->name ?? '—' }}</td>
      <td>{{ $p->account?->name }}</td>
      <td class="n">{{ $p->likes === null ? '—' : number_format($p->likes) }}</td>
      <td class="n">{{ $p->posts_count === null ? '—' : number_format($p->posts_count) }}</td>
      <td class="n">{{ $p->revision }}</td>
      <td>{{ $p->last_success_at?->diffForHumans() ?? '—' }}</td>
      <td class="{{ in_array($p->last_attempt_status, ['success','unchanged','stale']) ? 'ok' : 'bad' }}">
        {{ $p->last_attempt_status ?? '—' }} {{ $p->last_attempt_at?->diffForHumans() }}</td>
      <td class="bad">{{ $p->last_failure_reason }} @if($p->last_failure_at)({{ $p->last_failure_at->diffForHumans() }})@endif</td>
      <td>{{ $p->next_refresh_at?->diffForHumans() ?? '—' }}</td>
    </tr>
  @endforeach
</table>
