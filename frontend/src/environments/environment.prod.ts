// GitHub Pages: the site is static, so Predict calls the PHP API on the visitor's own
// machine (docker compose up -d). Without it, the page shows the offline state.
export const environment = {
  production: true,
  apiBaseUrl: 'http://localhost:8000',
};
