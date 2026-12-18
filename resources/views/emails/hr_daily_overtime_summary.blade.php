<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>End-of-Day Overtime Summary</title>
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f4f7f6;
            margin: 0;
            padding: 0;
            color: #333;
        }

        .container {
            max-width: 740px;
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

        table {
            width: 100%;
            border-collapse: collapse;
            margin: 20px 0;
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
            <h1>End-of-Day Overtime Summary</h1>
        </div>
        <div class="content">
            <p>Hello HR Team,</p>
            <p>Below is the list of employees who marked overtime on <strong>{{ $date }}</strong> ({{ $overtimeEmployees->count() }} total):</p>

            <table>
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Employee ID</th>
                        <th>Department</th>
                        <th>Punch In</th>
                        <th>Punch Out</th>
                        <th>Worked Time</th>
                        <th>Overtime Taken</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($overtimeEmployees as $row)
                        <tr>
                            <td>{{ $row['name'] }}</td>
                            <td>{{ $row['employee_code'] ?? '-' }}</td>
                            <td>{{ $row['department'] ?? '-' }}</td>
                            <td>{{ $row['punch_in'] ?? '-' }}</td>
                            <td>{{ $row['punch_out'] ?? '-' }}</td>
                            <td>{{ $row['worked_formatted'] ?? '-' }}</td>
                            <td><strong>{{ $row['overtime_formatted'] ?? '-' }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <p>Please review and confirm these overtime entries in the HRMS portal.</p>
        </div>
        <div class="footer">
            &copy; {{ date('Y') }} Mostech HRMS. All rights reserved.
        </div>
    </div>
</body>

</html>
