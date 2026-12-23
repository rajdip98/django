# Billing

GST billing for Indian shops, freelancers, wholesalers and schools. It is a Django web app that you open in Chrome or Chromium and can install as an app.

- **Billing screen** with barcode or name search, custom items, discounts, part payment and monthly instalments
- **GST**: CGST and SGST or IGST by place of supply, HSN/SAC codes, prices with or without tax, checked GSTINs
- **Printing**: A4 bills, 80 mm receipts and payment receipts, printed or saved as PDF from the browser
- **Stock** that falls as you bill, with low-stock warnings and a history
- **Dues** with overdue amounts, credit limits and WhatsApp reminder links
- **Reports** by day, month, GST rate and payment method, with a CSV download
- **Owner and cashier logins**. Cashiers make bills and take payments. Only owners see reports, stock, staff and settings, or cancel bills.

The business type in Settings changes the wording and defaults. Every feature works in every type.

## Run it on your computer

### Windows shop PC

1. Install [Python 3.13](https://www.python.org/downloads/).
2. Download this repository as a ZIP and extract it.
3. Double-click **Start Billing**. The first start sets things up, then the app opens in your browser.

Bills are kept in the `BillingData` folder in your user folder, so replacing the program does not touch them. Each start saves a backup in `BillingData\backups` and keeps the latest 30. Copy that folder to a USB drive or cloud storage regularly, because a backup on the same PC is lost if the PC is.

To restore, close the app, then copy a backup over `BillingData\db.sqlite3`.

To let phones or other PCs on your own network use it, run `"Start Billing.bat" --network` from a command prompt. This connection is not encrypted, so never use it on public Wi-Fi.

### Other ways

With Docker, which keeps your data in a volume:

```bash
docker compose -f compose.local.yaml up --build
```

Or with Python 3.11 or newer, from the `app` folder:

```bash
pip install -r requirements.txt
```

```bash
DEBUG=True python manage.py migrate
```

```bash
DEBUG=True python manage.py runserver
```

Open http://localhost:8000. The first visit asks you to create the owner account, so do this before you share the address. To install it, use the install button in Chrome's address bar.

Run the tests from the `app` folder:

```bash
python manage.py test
```

## Settings for a server

| Variable | Purpose |
| --- | --- |
| `DATA_DIR` | Folder for the database and secret key. Put it on persistent storage and back it up. |
| `DJANGO_SECRET_KEY` | Optional. Without it, a private key is created in `DATA_DIR`. |
| `CSRF_TRUSTED_ORIGINS` | Your HTTPS address, such as `https://billing.example.com`. Separate several with spaces. |

> [!WARNING]
> `compose.yaml` deploys to Defang **without persistent storage**, so every deployment erases all bills. Use it for demos only. The first person to open a fresh deployment can create the owner account.

Browsers only allow installing from `localhost` or an HTTPS address. The app needs a connection to its server and does not make bills offline.

## Not included

E-invoicing (IRN), e-way bills, credit notes, GST return filing, composition scheme and cess. Check your bill format with your accountant before you rely on it.

## Deployment

> [!NOTE]
> Download [Defang CLI](https://github.com/DefangLabs/defang)

### Defang Playground

Deploy your application to the Defang Playground by opening up your terminal and typing:
```bash
defang compose up
```

### BYOC (AWS)

If you want to deploy to your own cloud account, you can use Defang BYOC:

1. [Authenticate your AWS account](https://docs.aws.amazon.com/cli/latest/userguide/cli-chap-configure.html), and check that you have properly set your environment variables like `AWS_PROFILE`, `AWS_REGION`, `AWS_ACCESS_KEY_ID`, and `AWS_SECRET_ACCESS_KEY`.
2. Make sure to update the `CSRF_TRUSTED_ORIGINS` setting in the `settings.py` file to include an appropriate domain.
3. Run in a terminal that has access to your AWS environment variables:
    ```bash
    defang --provider=aws compose up
    ```

---

Title: Billing

Short Description: GST billing built with Django and SQLite.

Tags: Django, SQLite, Python

Languages: python
