<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Pick your seats</title>
  <link rel="icon" href="data:,">
  <link rel="stylesheet" href="/style.css">
</head>
<body>
  <header>
    <h1 id="show-name">Loading…</h1>
    <p id="show-info"></p>
  </header>
  <main>
    <section aria-label="Seat map">
      <div class="stage">Stage</div>
      <div id="map"></div>
      <ul class="legend">
        <li><i class="seat"></i> Free <b id="free-count"></b></li>
        <li><i class="seat selected"></i> Your pick</li>
        <li><i class="seat held"></i> On hold</li>
        <li><i class="seat sold"></i> Sold</li>
        <li><i class="seat owned"></i> Yours</li>
      </ul>
    </section>
    <aside>
      <div id="panel"></div>
      <p id="message" role="status"></p>
      <div id="bookings"></div>
    </aside>
  </main>
  <script type="module" src="/app.js"></script>
</body>
</html>
