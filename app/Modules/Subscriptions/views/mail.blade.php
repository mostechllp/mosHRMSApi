<!DOCTYPE html>
<html lang="en">
<body style="font-family: Arial, sans-serif; color: #111827; line-height: 1.6;">
    <h2>{{ $title }}</h2>
    <p>Hello {{ $clientName }},</p>
    @foreach ($lines as $line)
        <p>{{ $line }}</p>
    @endforeach
    <p>Regards,<br>{{ config('app.name') }}</p>
</body>
</html>
