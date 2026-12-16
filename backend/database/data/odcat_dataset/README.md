# ODCAT dataset

A cleaned, merged dataset for the ODCAT website, built from:

| Source file | Rows used |
|---|---|
| `dataset_for_odonor/hospitals.xlsx` | 40 hospitals |
| `dataset_for_odonor/donors.xlsx` | 1,200 donors |
| `dataset_for_odonor/recipients.xlsx` + `waitlist.xlsx` | 1,200 recipients (the waitlist row is merged into each recipient) |
| `Kidney_Organ_SupplyChain_RawDataset.csv` | 1,000 rows, split into 1,000 donors and 1,000 recipients |
| `dataset_for_odonor/organ_inventory.xlsx` | **Not used.** It is a summary the website calculates itself, and its figures would disagree with the real counts. |

## Files

| File | Rows | What it holds |
|---|---|---|
| `hospitals.csv` | 40 | Transplant hospitals |
| `donors.csv` | 2,200 | Registered donors: 1,200 deceased-donation pledges and 1,000 living kidney donors |
| `recipients.csv` | 2,200 | Patients needing an organ, with their waiting-list status |
| `odcat_dataset.xlsx` | | The same three tables as sheets, with headers frozen and filters on |
| `build/` | | Scripts that rebuild these files byte-for-byte (`build_dataset.py`) and check them (`verify.py`) |

The CSVs are UTF-8. Values use the website's own formats:
- Organ names are lowercase (`kidney`).
- Blood types are `A+` … `O-`.
- Gender is `Male`, `Female` or `Other`.
- Statuses match the database enums.

## Duplicates

- Every row has a new ID (`HSP-001`, `DNR-00001`, `RCP-00001`), plus `source` and `source_id` giving the exact row it came from. Each source row is used exactly once.
- There are no repeated IDs, names, emails or CNICs anywhere in the dataset.
- The Excel files and the CSV share no identifier, and nothing links a person in one to a person in the other, so they are treated as different people.
- **Import note:** the website already holds the first 250 kidney CSV rows, loaded by `KidneyDatasetSeeder`. An importer should match on `source` + `source_id` and update those rows rather than create them again.

## Privacy

- The source data has no names or contact details. Every name here is made up from the same Pakistani name lists the website's seeders use.
- **CNICs start with `00000-`.** Real CNICs start with a province code from 1 to 7, so these can never belong to a real person. The last digit follows the real rule: odd for male, even for female.
- **Emails use the reserved `.test` domain** (`dnr-00001@odcat-dataset.test`), which can never receive mail.
- **No phone numbers.** A made-up Pakistani mobile number could belong to someone real. An importer should leave phone empty.
- Hospital names are invented. Names that borrowed real hospital brands were changed (see below).

## Changes made to the source data

### Hospitals
- **Duplicate name.** H002 and H008 were both "Noor Peshawar Transplant Institute". H008 is now "Noor Peshawar Teaching Hospital".
- **Real brands removed.** Names starting "Indus" became "Crescent", and "Al-Shifa" became "Sehat". "Indus Hospital" and "Shifa" are real Pakistani hospitals. This affects 10 hospitals; each row's `changes` column says which.
- **Website fields added:** province, address, latitude and longitude (city centre plus up to about 3 km, so hospitals in one city don't share a point), registration and licence numbers, contact person, email.

### Donors from `donors.xlsx`
- **Contradictions fixed.** 156 donors were "Active" without medical clearance. They are now `pending_clearance`, not `active`.

  | Source status | `donor_status` | `verification_status` | `case_status` |
  |---|---|---|---|
  | Active + cleared | `active` | `approved` | `approved` |
  | Active + not cleared | `pending_clearance` | `under_review` | `submitted` |
  | Deferred | `deferred` | `under_review` | `submitted` |
  | Inactive | `inactive` | `approved` or `under_review` (follows clearance) | `submitted` |

  The website has no "inactive" state. An importer should skip `inactive` donors or soft-delete them.
- **Donation type.** All are `deceased` (registry pledges). Heart, lung and pancreas cannot come from a living donor.

### Recipients from `recipients.xlsx` + `waitlist.xlsx`
- **Waiting time recomputed.** `days_on_waitlist` disagreed with `registration_date`. Added together, the two pointed to dates from 2024 to 2028. It is now counted from `registration_date` to **15 Dec 2026**. The source value is kept in `changes`. The website should count it live from the registration date.
- **Hospital moved to the patient's city.** Only 126 of 1,200 patients were registered at a hospital in their own city; the others were at hospitals hundreds of km away. Each is now at a hospital in their city. Gujranwala, Mardan and Sukkur have no transplant hospital, so their patients use the nearest one: Lahore, Peshawar and Hyderabad. 1,052 patients changed hospital, and each change is written in `changes`.
- **Urgency score.** `medical_score` (15–100) rises with urgency level, so it is a severity score. `urgency_score` = `medical_score` ÷ 10, on the website's 1–10 scale.
- **Waiting-list status mapping:**

  | Waitlist status | `waitlist_status` | `verification_status` | `case_status` |
  |---|---|---|---|
  | Waiting | `waiting` | `approved` | `approved` |
  | Matched | `matched` | `approved` | `approved` |
  | On Hold | `on_hold` | `under_review` | `submitted` |
  | Removed | `removed` | `approved` | `rejected` |

- **79 patients under 18** are guardian accounts:
  - `account_type = guardian`, with a parent's name, relationship and CNIC.
  - The child has no CNIC (children carry a B-form).
  - The child takes the parent's surname.
- **Dropped:** `priority_score`, because the website calculates its own allocation score.

### Kidney CSV
- **Not used: Organ_Status, Match_Status, organ tracking and scan fields.** They contradict each other:
  - 188 rows are "Transplanted" with no match.
  - 194 rows are "Transplanted" from a donor without medical approval.
  - 9 tracking IDs are used twice.
  - Every scan falls in one week of June 2025.

  They describe an organ shipment, not a patient's place on the list. Every CSV patient is on the list as `waiting`, and no transplants are created.
- **Not used: donor age and weight limits** (18–70, 45–85 kg). These are a policy setting, identical on every row.
- **The pairing is not kept.** Each patient becomes a kidney recipient and each donor a **living** kidney donor. The website has no directed-donation link.
- **Blood types.** The CSV has ABO groups only. Rh was drawn so that about 8% are Rh-negative, matching the Excel data. Note: AB is 27% of the CSV, which is high for Pakistan (about 8%); the groups were kept as given.
- **Urgency score.** Built from the diagnosis band (CKD stage 4: 3–5, stage 5: 5–7.5, ESRD: 7–9.5), placed within the band by `Biological_Markers`.
- **Donor clearance.** Donor medical approval "No" (495 donors) means `pending_clearance`.
- **Kept:** weight and BMI, in `weight_kg` and `bmi`. The website has no column for them.

## Generated values

Some fields the website needs are not in any source file. They were generated, and every row lists them in its `generated_fields` column. Generation is seeded by the row's own ID, so each rebuild gives the same values.

| Field | How |
|---|---|
| Names | Pakistani name lists, following the recorded gender. A three-part name is used only when the two-part one is already taken. |
| Date of birth | Makes the person exactly `age_at_registration` on their registration date. Every donor is 18 or older at registration. |
| Gender, city, registration date (kidney CSV only) | Gender is 50/50. City follows the Excel distribution. Registration dates are spread over the Excel window, 13 Feb 2024 to 12 Feb 2026. |
| Diagnosis (Excel recipients) | A common cause for the organ, with a child or adult version by age. Hepatitis C and B are weighted in for liver, as they lead in Pakistan. |
| Comorbidity (0–10) | Rises with age, with variation. +1 for BMI ≥ 30 or < 16 (kidney CSV). |
| `survival_estimate` | The website's own formula (`RecipientController::survivalEstimate`). |
| `family_informed` | `yes` for active donors; about 60% otherwise. |

## Totals

| | |
|---|---|
| Hospitals | 40 in 12 cities |
| Donors | 2,200: 1,269 active, 651 pending clearance, 133 deferred, 147 inactive |
| Donor pledges | kidney 1,605, liver 230, lung 137, heart 129, pancreas 99 |
| Recipients | 2,200: 1,883 waiting, 123 matched, 140 on hold, 54 removed; 79 guardian accounts |
| Organs needed | kidney 1,529, liver 271, lung 183, heart 148, pancreas 69 |

## Rebuild and check

```
python -I build/build_dataset.py <dataset_for_odonor folder> <kidney csv> <output folder>
python -I build/verify.py <output folder>
```

`verify.py` checks:
- uniqueness of IDs, names, emails and CNICs;
- that every source row is used exactly once;
- blood types and organ names against the website's lists;
- that age, date of birth and registration date agree, and donors are 18 or older;
- urgency and comorbidity ranges, and the survival formula;
- days on the list;
- that each hospital is in the patient's own or nearest city;
- guardian details for minors;
- that the workbook matches the CSVs.
