<!DOCTYPE html>
<html lang="en">
<body style="font-family: Arial, sans-serif; color: #1f2937;">
    <h2>FleetRent — Rental confirmation</h2>
    <p>Hello {{ $rental->customer->full_name }},</p>
    <p>Your rental has been confirmed.</p>
    <table cellpadding="6" style="border-collapse: collapse;">
        <tr><td><strong>Reference</strong></td><td>#{{ $rental->id }}</td></tr>
        <tr><td><strong>Vehicle</strong></td><td>{{ $rental->car->brand?->name }} {{ $rental->car->model }} ({{ $rental->car->plate_number }})</td></tr>
        <tr><td><strong>Start date</strong></td><td>{{ $rental->start_date->toDateString() }}</td></tr>
        <tr><td><strong>End date</strong></td><td>{{ $rental->end_date->toDateString() }}</td></tr>
        <tr><td><strong>Total price</strong></td><td>{{ number_format((float) $rental->total_price, 2) }}</td></tr>
    </table>
    <p>Thank you for choosing FleetRent.</p>
</body>
</html>
