{{ $details['heading'] }}

Hello {{ $details['patient_name'] }},

{{ $details['intro'] }}

Appointment: {{ $details['milestone'] }} follow-up
Date and time: {{ $details['date_time'] }} ({{ $details['timezone'] }})
Appointment clinic or location: {{ $details['clinic_location'] }}

Hospital where you received treatment: {{ $details['hospital_name'] }}
Hospital address: {{ $details['hospital_address'] }}
@if ($details['hospital_phone'])
Hospital phone: {{ $details['hospital_phone'] }}
@endif

For private appointment information, sign in to your ODCAT account: {{ $details['account_url'] }}
If you need to change this visit or have questions, contact the hospital using the details above.

This message does not include clinical notes or diagnosis details.
