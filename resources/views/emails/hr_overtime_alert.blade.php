<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Overtime Confirmation Request</title>
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f4f7f6;
            margin: 0;
            padding: 0;
            color: #333;
        }

        .container {
            max-width: 600px;
            margin: 20px auto;
            background: #ffffff;
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        }

        .header {
            background-color: #1d4ed8;
            color: white;
            padding: 24px 30px;
            text-align: center;
        }

        .header h1 {
            margin: 0;
            font-size: 22px;
        }

        .content {
            padding: 30px;
        }

        .info-box {
            background-color: #f9fafb;
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            padding: 20px;
            margin: 20px 0;
        }

        .info-box p {
            margin: 10px 0;
        }

        .label {
            font-weight: bold;
            color: #6b7280;
            width: 160px;
            display: inline-block;
        }

        .value {
            color: #111827;
        }

        .footer {
            padding: 16px 20px;
            text-align: center;
            font-size: 12px;
            color: #6b7280;
            border-top: 1px solid #e5e7eb;
        }
    </style>
</head>

<body>
    <div class="container">
        <div class="header">
            <h1>Overtime Confirmation Required</h1>
        </div>
        <div class="content">
            <p>Hello HR Team,</p>
            <p>An employee has taken overtime today and requires same-day HR confirmation.</p>

            <div class="info-box">
                <p><span class="label">Employee:</span> <span class="value">{{ trim($employee->first_name . ' ' . $employee->last_name) }}</span></p>
                <p><span class="label">Employee ID:</span> <span class="value">{{ $employee->employee_id ?? $employee->id }}</span></p>
                <p><span class="label">Date:</span> <span class="value">{{ $date }}</span></p>
                <p><span class="label">Overtime Taken:</span> <span class="value"><strong>{{ $overtimeFormatted }}</strong> ({{ $overtimeMinutes }} mins)</span></p>
                @if($punchInTime)
                    <p><span class="label">Punch In:</span> <span class="value">{{ $punchInTime }}</span></p>
                @endif
                @if($punchOutTime)
                    <p><span class="label">Punch Out:</span> <span class="value">{{ $punchOutTime }}</span></p>
                @endif
                @if($reason)
                    <p><span class="label">Reason / Notes:</span> <span class="value">{{ $reason }}</span></p>
                @endif
                <p><span class="label">Request ID:</span> <span class="value">#{{ $attendanceRequest->id }}</span></p>
            </div>

            <p>Please review and confirm or reject this overtime request today in the HRMS portal.</p>
        </div>
        <div class="footer">
            &copy; {{ date('Y') }} Mostech HRMS. All rights reserved.
        </div>
    </div>
</body>

</html>
