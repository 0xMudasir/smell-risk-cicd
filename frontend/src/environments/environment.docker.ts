// Docker images: the web server that serves the app also answers /api, so the API has the
// same origin and needs no base URL.
export const environment = {
  production: true,
  apiBaseUrl: '',
};
