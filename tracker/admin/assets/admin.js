(function () {
  function closeSidebar() {
    document.body.classList.remove('ta-sidebar-open');
  }

  function toggleSidebar() {
    document.body.classList.toggle('ta-sidebar-open');
  }

  document.addEventListener('click', function (e) {
    // Click on overlay closes sidebar (overlay is body::before)
    if (document.body.classList.contains('ta-sidebar-open')) {
      var sidebar = document.getElementById('taSidebar');
      var toggle = document.getElementById('taSidebarToggle');

      if (toggle && (toggle === e.target || toggle.contains(e.target))) return;
      if (sidebar && (sidebar === e.target || sidebar.contains(e.target))) return;

      closeSidebar();
    }
  });

  var btn = document.getElementById('taSidebarToggle');
  if (btn) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      toggleSidebar();
    });
  }
})();