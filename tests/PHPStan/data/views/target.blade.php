@use('Tests\PHPStan\Data\DeadCode\BladeTarget')
@use('Tests\PHPStan\Data\DeadCode\BladeEnum', 'Kind')
@inject('svc', 'Tests\PHPStan\Data\DeadCode\BladeService')
{{-- BladeTarget::commented() は注釈の中なので数えない --}}
<p>{{ BladeTarget::shown() }} {{ BladeTarget::LABEL }} {{ Kind::Shown->value }}</p>
<p>{{ $svc->listed() }} {{ $mailVar }}</p>
