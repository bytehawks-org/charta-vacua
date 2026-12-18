// Charta Vacua Swagger UI initializer (ADR-010 rev. 2). Project code; the vendored files are in ./swagger-ui and stay unmodified.
// validatorUrl is null: the default validator would send the document URL to an external host.
// Nothing here stores a token or calls an operation: "Try it out" is off and no authorization is persisted.
window.ui = SwaggerUIBundle({
  url: '/api/openapi.json',
  dom_id: '#swagger-ui',
  validatorUrl: null,
  persistAuthorization: false,
  tryItOutEnabled: false,
  deepLinking: false
});
