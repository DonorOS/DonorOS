Hello {{ $name }},

You have been given an account in {{ $organization }}'s donor workspace, as {{ $role->getLabel() }}. Choose a password to start using it:

{{ $url }}

The link works until {{ $expires->format('F j, Y') }}. If it has stopped working, ask an admin to send the invitation again.
