# FHCP Clinic Plugin

Connects the point of sale to the FHCP clinic system. The cashier picks a clinic patient at the till, and when the sale or return is completed it is recorded as a payment on that patient in the clinic system.

The plugin is self-contained: it adds no file to core, and everything it installs (its settings, its module entry and its two tables) is removed again on uninstall.

## What it adds

- A **Clinic** module on the home menu: find a patient by name, phone or patient number and start a sale for them. The same page lists the sales recorded in the clinic system and any still waiting, with a **Retry now** button.
- A line in the register's checkout area saying which clinic patient the sale is for, or a patient search when there is none.
- Automatic recording of every completed sale (receipt or invoice) and return whose customer is a clinic patient.

A patient chosen at the till is saved as an ordinary customer (name and phone only) and linked to their clinic patient number, so the next time they can also be picked from the register's own customer box. The point of sale stores no medical information.

Stock, prices and receipts stay entirely in the point of sale. Nothing about stock is exchanged with the clinic system.

## Requirements

| Setting | Where it comes from |
| --- | --- |
| Clinic system address | The clinic system, **Point of sale** page |
| Integration key | Created on the same page; shown there once |

The address must start with `https://`. The point of sale must be able to reach it; the clinic system never calls the point of sale, so no inbound access is needed.

## Installation

1. **Plugins → FHCP Clinic → Install.** This creates the settings, registers the `fhcp` module and permission, and creates the tables `fhcp_patient_links` and `fhcp_sale_sync`.
2. **Enable** the plugin.
3. **Configure** (the gear icon on the plugin row): enter the address and the key, then **Test connection**. A working connection answers with the clinic's name.
4. **Grant the Clinic permission** to the cashiers who should use it (Employees → edit → permissions). Searching for patients from the register needs only the existing Sales permission.

The key is stored encrypted and is never rendered back into the form: leave the field blank to keep the stored key, or type a new one to replace it.

## What is sent

One message per completed sale or return, for a customer who is a clinic patient:

- the patient number, the sale date and the receipt number;
- the money received. Change given is not counted, and any part left on account ("Due") is left out;
- how it was paid, the items and quantities, and the cashier's name.

A return is sent as a negative amount. A sale with no clinic patient on it is not sent at all.

Each sale is identified to the clinic system by this till's id (shown in the settings as **This POS**) and the sale number, and the clinic system records it once however many times it is sent.

## When the clinic system cannot be reached

The sale always completes. It is kept in `fhcp_sale_sync` and sent again later:

- attempts are spaced 1, 2, 4 … minutes apart, up to an hour;
- waiting sales go out with the next successful sale, when someone signs in, or when **Retry now** is chosen on the Clinic page. There is no background job;
- after the clinic system fails to answer, the next two minutes of sales are queued without waiting on it, so an outage costs the cashier one short delay and not one per sale.

A sale the clinic system refuses outright (for example the patient no longer exists there) is shown as **Refused** with the reason and is only tried again by **Retry now**.

## Limits

- A sale that is edited or deleted in the point of sale after it was completed is not changed in the clinic system. Correct the payment there by hand.
- Suspended sales, quotes and work orders are not sent; only completed sales and returns are.

## Uninstalling

Uninstall removes the module, the permission and the settings, and **drops both tables**: the patient links and the record of what was sent, including sales still waiting. Customers already created stay as ordinary customers. Disable the plugin instead if you only want to stop sending.

## Support

This plugin is not part of Open Source Point of Sale and is not supported by that project.
