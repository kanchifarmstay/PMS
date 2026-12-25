# Group package calendars

## Taking a Package C booking

Use the [Package C direct booking page](https://kanchifarmstay.com/room-details.html?id=group-package-c) or enter one reservation against **Group Package C** in the PMS. Selecting that package reserves White Villa’s first floor, Pondside Retreat, Tranquil Retreat and Nature’s Nest. The PMS also blocks both individual White Villa rooms and Packages A and B. A direct C hold leaves Wooden Villa and Wooden Cottage independent in the PMS. Airbnb can also close them via A’s linked calendar. Check both after release.

For a staff booking, check the most recent imports in [Channels](https://kanchifarmstay.com/channel-manager/admin.php?section=channels) and run Sync Now if needed. Check for newly received reservations on Airbnb before committing the stay. If a feed fails, reconcile the affected calendar first. An Airbnb reservation can arrive between syncs.

After confirmation, refresh the Kanchi PMS feeds on the affected Airbnb calendars and verify that the occupied nights are closed. Checkout day stays open unless another stay or restriction covers it. For a cancellation, cancel the one PMS reservation, refresh again and check for other bookings before treating a date as free.

## Airbnb calendar groups

| Main listing | Linked listings | Included guests | Airbnb fee per additional guest per night |
| --- | --- | ---: | ---: |
| [A](https://www.airbnb.co.in/rooms/1844943747536523618) | Wooden Villa, Wooden Cottage, Pondside Retreat, White Villa full first floor and both individual White Villa rooms | 10 | ₹800 |
| [B](https://www.airbnb.co.in/rooms/1844944797591128454) | Tranquil Retreat and Nature’s Nest | 8 | ₹800 |
| [C](https://www.airbnb.co.in/rooms/1844945798255407820), Request to Book | Shared across A and B, managed by the PMS | 14 | ₹800 |

The unlisted whole-farm Airbnb calendar retains Camping and Tent House. Review its room coverage before reactivating it. The PMS whole-property rules remain independent of the Airbnb groups.

## Package C request workflow

This is a staff-assisted workflow. C was listed on 24 December 2026 with approval required for all guests. Always consult the [Package C review page](https://kanchifarmstay.com/channel-manager/package-c.php), even if Airbnb shows an open night. Do not enable Instant Book for C. A successful PMS import does not prove that an OTA has downloaded a closure.

1. In **Channels → Review Package C**, run **Sync now**. The PMS requires fresh successful imports for every active channel covering C and one active Airbnb feed per affected listing. A failed check stops allocation. Review unexpected or missing connections in Channels.
2. For a pending Airbnb request, check the listing, dates, guest count, fees and all live reservations. Before any acceptance, pre-approval or offer, place one inventory hold for the exact nights. This makes a PMS allocation only. No payment, messaging or guest booking is created. If C itself is blocked by the pending request, confirm that on Airbnb first. Only a single matching Airbnb unavailability block qualifies. A reservation, mismatched dates, duplicate block or unexplained closure must stop the review.
3. Refresh the imported PMS calendar on each affected Airbnb listing. Check A, B, the shared rooms, White Villa’s floor and individual rooms, the whole farm and any other sales channels. Verify that all are closed or unlisted for every night. A stale, ambiguous or conflicting block requires reconciliation. Never remove another guest’s booking to clear a check.
4. Check the recorded feed requests. The PMS requires an export containing the hold for each active Airbnb target. Only the whole farm and White Villa full-floor listings allow a manual unlisted check if a feed request is missing. These timestamps indicate that the PMS generated a response, not that Airbnb applied it. Run **Sync now** again after the exports. For each returned closure, click the date on Airbnb and verify the source of the block. Match KanchiDirect, Direct or Kanchi PMS against the connected calendar. Confirm each source in the review. Do not infer the source from matching dates alone. Check the boxes for the closures you verified, then record the review. Check for new reservations immediately before accepting the exact request in Airbnb. The PMS cannot approve or decline it, or confirm the status of Airbnb’s booking settings. If there is a delay, repeat the review.
5. Leave the allocation in place for an accepted stay. It runs through the final occupied night in property time. Imported Airbnb bookings still follow the platform-wide echo filter. A pending request that expires or is declined, or a reservation cancelled in Airbnb, requires a fresh sync and a verified release. Refresh the affected calendars again after release, then sync the PMS once more and check for residual blocks. Do not extend or move a reservation without covering the new nights first.

**Before relaunching after a change**, verify on staging that the new table exists and the dedicated hold closes A, B, the whole farm, all C components and direct C checkout, while its own Airbnb C feed omits that hold. Use controlled dates with the listing unlisted to check real imports, post-hold sync and release on every channel. Check that ordinary payment holds still close Airbnb C. If a request itself creates an indistinguishable availability block or any channel remains open, keep C unlisted. Do not roll back this feature with active allocations.

## Limits of simultaneous sales

The PMS excludes Airbnb-originated stays from outbound Airbnb iCal feeds to prevent loops. A and B use Airbnb’s own links for those closures. In this account Airbnb excludes already-linked rooms from the list of eligible rooms for C. A successful feed refresh alone cannot verify C’s availability.

For automated sales without staff checks, use an authorized channel integration that can update availability per listing from a shared inventory pool. Before enabling bookings, verify both directions for an Airbnb reservation in A, B, each shared room and C, including modification and cancellation. Confirm that a Wooden Villa or Wooden Cottage booking by itself leaves C open. Preserve the destination filter on iCal exports.

The Package C tests in `tests/run.php` cover PMS holds, direct bookings, cancellations, independent rooms and Airbnb-originated conflicts. They use an isolated database and do not create live reservations.
