# Kalerm Russia — новый сайт

Редизайн сайта [kalerm.ru](https://kalerm.ru): профессиональные кофемашины Kalerm для бизнеса.
Спокойная светлая айдентика, чёрный и красный — акценты, белый фон и светло-серые поверхности.

## Стек

- [Astro 7](https://astro.build) — статическая генерация, ноль клиентского JS по умолчанию
- Чистый CSS (дизайн-токены в `src/styles/global.css`), Manrope + JetBrains Mono (локально, через `@fontsource-variable`)
- Минимальный ванильный JS: мобильное меню, аккордеон FAQ, фильтр каталога, маска телефона, отправка форм
- Cloudflare Pages: статика + Pages Function `public/_worker.js` для приёма заявок

## Команды

```bash
npm install
npm run dev      # http://localhost:4321
npm run build    # сборка в dist/
npm run preview  # локальный просмотр сборки
```

## Структура

```
public/
  _worker.js        # Pages Function: POST /api/lead → Cloudflare KV (LEADS) + опциональный webhook
  images/           # логотип, вырезки моделей, композиции решений, OG-картинка
src/
  components/       # Header, Footer, LeadForm, ProductCard, CTA, Icon
  data/site.ts      # контакты, навигация, модели и характеристики, решения, этапы, FAQ
  layouts/          # BaseLayout (SEO, метрика, cookie-баннер), LegalLayout
  pages/            # главная, каталог и карточки моделей, решения, сервис, аренда, FAQ,
                    # контакты, юридические документы, 404
  scripts/main.js   # интерактивность
  styles/global.css # дизайн-система
```

## Заявки с форм

Формы отправляют JSON на `POST /api/lead`. Обработчик в `public/_worker.js`:

- сохраняет заявку в KV-namespace, привязанный к проекту Pages как `LEADS`;
- если задана переменная окружения `LEAD_WEBHOOK_URL`, дублирует заявку POST-запросом туда;
- отклоняет honeypot-спам и некорректные телефоны.

Без привязки KV форма всё равно вернёт успех пользователю, но заявка не сохранится —
поэтому namespace `LEADS` нужно привязать к проекту Pages (Settings → Functions → KV namespace bindings).

## Деплой

Проект собирается статически и разворачивается на Cloudflare Pages (Direct Upload).
`_worker.js` попадает в корень сборки и автоматически подхватывается как Pages Function.
Домен проекта: `kalerm.pages.dev`.

## Контент

Тексты, характеристики и юридические документы перенесены с действующего kalerm.ru.
Изображения моделей подготовлены из официальных рендеров Kalerm.

## Автодеплой

Каждый пуш в `main` запускает workflow `.github/workflows/deploy.yml`, который дергает
deploy hook проекта Cloudflare Pages `kalerm` — Cloudflare собирает сайт из репозитория
и публикует новую версию на `kalerm.pages.dev`.

Параллельно workflow `.github/workflows/deploy-regru.yml` собирает статический сайт и
выгружает его на REG.RU по FTP. Папка `api/` исключена из статической выгрузки, чтобы
не затереть production-обработчики. После выгрузки workflow отдельно обновляет
`api/order.php` через FTPS; настройки с вебхуком лежат в `api/config.php` и в Git не
попадают.

## Заказы из корзины на REG.RU

Checkout отправляет JSON на `POST /api/order`. На production работает
`ru-hosting/api/order.php`: он создаёт контакт и сделку в воронке «Kalerm» (ID 13),
передаёт состав заказа, доставку, оплату, согласия, UTM, Click ID и сессию Calltouch,
а резервную копию заказа пишет в `kalerm-leads/orders-YYYY-MM.jsonl`.

Перед первым деплоем скопируйте `ru-hosting/api/config.example.php` в
`ru-hosting/api/config.php` на хостинге и укажите реальный вебхук Битрикс24. Этот файл
не коммитится. Красивый адрес `/api/order` включается правилом в `ru-hosting/.htaccess`.
