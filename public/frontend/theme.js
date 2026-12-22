// Loaded before the page is drawn, so a dark page never flashes white.
document.documentElement.dataset.theme = localStorage.getItem('ims-theme') === 'dark' ? 'dark' : 'light';
