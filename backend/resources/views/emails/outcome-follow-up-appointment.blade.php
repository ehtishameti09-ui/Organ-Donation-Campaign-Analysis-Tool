<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $details['subject'] }}</title>
</head>
<body style="margin:0;background:#f3f6fa;color:#243247;font-family:Arial,Helvetica,sans-serif;">
    <div style="max-width:640px;margin:0 auto;padding:32px 16px;">
        <div style="overflow:hidden;background:#fff;border:1px solid #e1e7ef;border-radius:14px;box-shadow:0 8px 24px rgba(20,44,74,.08);">
            <div style="padding:24px 30px;background:#155b91;color:#fff;">
                <div style="font-size:12px;font-weight:700;letter-spacing:1.2px;text-transform:uppercase;opacity:.85;">ODCAT · Patient care</div>
                <h1 style="margin:10px 0 0;font-size:23px;line-height:1.3;">{{ $details['heading'] }}</h1>
            </div>
            <div style="padding:28px 30px;">
                <p style="margin:0 0 18px;font-size:16px;line-height:1.6;">Hello {{ $details['patient_name'] }},</p>
                <p style="margin:0 0 22px;font-size:15px;line-height:1.7;color:#526174;">{{ $details['intro'] }}</p>

                <div style="margin:0 0 22px;padding:18px 20px;background:#f5f8fc;border:1px solid #e3eaf3;border-radius:10px;">
                    <div style="margin-bottom:14px;">
                        <div style="font-size:11px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;color:#718096;">Appointment</div>
                        <div style="margin-top:5px;font-size:16px;font-weight:700;color:#1c3857;">{{ $details['milestone'] }} follow-up</div>
                        <div style="margin-top:4px;font-size:14px;line-height:1.6;">{{ $details['date_time'] }} ({{ $details['timezone'] }})</div>
                    </div>
                    <div style="margin-bottom:14px;">
                        <div style="font-size:11px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;color:#718096;">Appointment clinic or location</div>
                        <div style="margin-top:5px;font-size:14px;line-height:1.6;">{{ $details['clinic_location'] }}</div>
                    </div>
                    <div>
                        <div style="font-size:11px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;color:#718096;">Hospital where you received treatment</div>
                        <div style="margin-top:5px;font-size:14px;font-weight:700;line-height:1.6;">{{ $details['hospital_name'] }}</div>
                        <div style="font-size:14px;line-height:1.6;">{{ $details['hospital_address'] }}</div>
                        @if ($details['hospital_phone'])
                            <div style="font-size:14px;line-height:1.6;">Phone: {{ $details['hospital_phone'] }}</div>
                        @endif
                    </div>
                </div>

                <p style="margin:0 0 18px;font-size:14px;line-height:1.7;color:#526174;">For private appointment information, sign in to your ODCAT account. If you need to change this visit or have questions, contact the hospital using the details above.</p>
                <a href="{{ $details['account_url'] }}" style="display:inline-block;padding:12px 18px;background:#155b91;border-radius:8px;color:#fff;font-size:14px;font-weight:700;text-decoration:none;">Sign in to ODCAT</a>
                <p style="margin:24px 0 0;font-size:13px;line-height:1.6;color:#718096;">Your care team is looking forward to supporting you. This message does not include clinical notes or diagnosis details.</p>
            </div>
            <div style="padding:16px 30px;background:#f8fafc;border-top:1px solid #e7edf4;color:#8491a2;font-size:11px;line-height:1.6;">
                This is an automated appointment update from ODCAT. Please do not reply to this email.
            </div>
        </div>
    </div>
</body>
</html>
