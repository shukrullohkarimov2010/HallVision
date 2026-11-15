<x-mail::message>
# {{ __('mail.invitation.greeting') }}

{{ __('mail.invitation.line', ['inviter' => $inviter->name, 'organization' => $invitation->organization->name, 'role' => __('mail.roles.'.$invitation->role->value)]) }}

<x-mail::button :url="$acceptUrl">
{{ __('mail.invitation.action') }}
</x-mail::button>

{{ __('mail.invitation.expires', ['days' => \App\Services\Team\InvitationService::TTL_DAYS]) }}
</x-mail::message>
