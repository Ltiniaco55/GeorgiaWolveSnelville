<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Georgia Wolves: pagos siempre en USD

El Checkout de Stripe de la inscripción (`app/Support/RegistrationCheckout.php`) cobra siempre en dólares (`config/billing.php` > `currency`):

- Cada sesión fija `currency: usd`, también en modo `setup` (solo guardar la tarjeta).
- En modo `payment`, la sesión desactiva Adaptive Pricing (`adaptive_pricing.enabled = false`). Así Stripe no convierte el precio a la moneda local aunque esté activado en el Dashboard.
- El idioma del Checkout (`locale`) es el del formulario (inglés o español) y solo cambia los textos, no la moneda.

Por tanto, el importe no depende de la moneda, el idioma ni la ubicación del navegador. Una familia que paga desde México o con el navegador en español ve y paga lo mismo en USD. Lo comprueba `tests/Feature/RegistrationPaymentTest.php` ("Checkout always charges in USD…").

## Georgia Wolves: webhooks de Stripe

Stripe avisa en `POST /stripe/webhook` (Cashier). El endpoint de producción (Dashboard de Stripe → Developers → Webhooks, o `vendor/bin/sail artisan cashier:webhook`) debe suscribirse, además de los eventos propios de Cashier, a estos tres:

- `checkout.session.completed`: la familia terminó de pagar en Checkout. Se crea la suscripción y la inscripción pasa a `active` (`app/Listeners/CompleteRegistrationCheckout.php`).
- `invoice.paid`: se cobró una renovación. El cobro se guarda en `subscription_payments` y la inscripción vuelve a estar al día (`active`). La factura de $0 que crea la suscripción no se cuenta, porque ya se cobró en el Checkout.
- `invoice.payment_failed`: falló un cobro. La inscripción pasa a `past_due`, se guarda el motivo y se manda a la familia un email por cada intento fallido. No se cancela nada, porque Stripe reintenta el cobro.

La lista está en `config/cashier.php` > `webhook.events`.

Seguridad:

- La firma de Stripe se comprueba con `STRIPE_WEBHOOK_SECRET`. Fuera de `local` y de los tests, si falta el secreto, se rechaza cualquier webhook con un 503.
- Del cuerpo del webhook solo se usa el id del objeto. La sesión, la factura y la suscripción se vuelven a leer desde Stripe.
- Si Stripe falla al releerlas, se responde 5xx para que reenvíe el evento.
- Si la factura no es de ninguna inscripción nuestra, se anota un error en el log y se responde 200.

En local: `stripe listen --forward-to localhost/stripe/webhook`, y el `whsec_…` que muestra va a `STRIPE_WEBHOOK_SECRET` en `.env`.

**Pendiente:** `customer.subscription.deleted`. Cuando Stripe agota los reintentos y cancela la suscripción, la inscripción debe dejar de estar en `past_due`. Hasta que se implemente, se queda en `past_due` para siempre.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
