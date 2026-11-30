(function () {
  document.addEventListener('DOMContentLoaded', function () {
    var link = document.getElementById('cfc-booking-export-link');
    if (link) {
      link.addEventListener('click', function () {
        link.href = '/admin/content/bookings/export' + window.location.search;
      });
    }
  });
})();
