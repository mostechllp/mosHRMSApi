<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HR Missing Punch Alert</title>
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f4f7f6;
            margin: 0;
            padding: 0;
            color: #333;
        }

        .container {
            max-width: 680px;
            margin: 20px auto;
            background: #ffffff;
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        }

        .header {
            background-color: #b45309;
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

        h2 {
            font-size: 16px;
            color: #111827;
            margin-top: 24px;
            margin-bottom: 10px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
            font-size: 14px;
        }

        th, td {
            border: 1px solid #e5e7eb;
            padding: 10px 12px;
            text-align: left;
        }

        th {
            background-color: #f9fafb;
            color: #374151;
            font-weight: 600;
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
            <h1>Missing Punch-In / Punch-Out Report</h1>
        </div>
        <div class="content">
            <p>Hello HR Team,</p>
            <p>Below is the attendance summary for <strong>{{ $date }}</strong> of employees who have not yet punched in or punched out.</p>

            @if($type === 'both' || $type === 'punch_in')
                <h2>Not Yet Punched In ({{ $notPunchedIn->count() }})</h2>
                @if($notPunchedIn->isEmpty())
                    <p>All active employees have punched in.</p>
                @else
                    <table>
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Employee ID</th>
                                <th>Email</th>
                                <th>Department</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($notPunchedIn as $emp)
                                <tr>
                                    <td>{{ $emp['name'] }}</td>
                                    <td>{{ $emp['employee_code'] ?? '-' }}</td>
                                    <td>{{ $emp['email'] ?? '-' }}</td>
                                    <td>{{ $emp['department'] ?? '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            @endif

            @if($type === 'both' || $type === 'punch_out')
                <h2>Not Yet Punched Out ({{ $notPunchedOut->count() }})</h2>
                @if($notPunchedOut->isEmpty())
                    <p>All punched-in employees have punched out.</p>
                @else
                    <table>
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Employee ID</th>
                                <th>Punch-In Time</th>
                                <th>Department</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($notPunchedOut as $emp)
                                <tr>
                                    <td>{{ $emp['name'] }}</td>
                                    <td>{{ $emp['employee_code'] ?? '-' }}</td>
                                    <td>{{ $emp['punch_in'] ?? '-' }}</td>
                                    <td>{{ $emp['department'] ?? '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            @endif
        </div>
        <div class="footer">
            &copy; {{ date('Y') }} Mostech HRMS. All rights reserved.
        </div>
    </div>
</body>

</html>
