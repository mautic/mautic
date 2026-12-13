# Upgrading to Mautic 8.0

## Removed constants

`Mautic\LeadBundle\Segment\ContactSegmentFilterCrate::COMPANY_ALL_OBJECT`
(`company_all`) is removed. Use
`Mautic\LeadBundle\Segment\ContactSegmentFilterCrate::COMPANY_OBJECT`
(`company`) for associated-company filters. Use
`Mautic\LeadBundle\Segment\ContactSegmentFilterCrate::COMPANY_PRIMARY_OBJECT`
(`company_primary`) only for primary-company filters.

## Notes

### Filters saved on unreleased development builds

Before upgrading an earlier 8.x development installation, record or export each
affected segment's field aliases, operators, values, objects, negation and AND/OR
grouping while the old editor can still display them. After upgrading,
`company_all` rows are absent from the editor's choices and cannot be inspected
there to reconstruct their definitions. Keep segment rebuild jobs paused until
the replacement filters are saved and checked.

Copying a filter definition does not by itself guarantee the same segment
membership across development snapshots. In particular, associated-company
empty/negative filters can match contacts without a company. Record representative
membership before upgrading, then compare the recreated filters on a disposable
copy or test segment, including contacts with no company and contacts with
primary and secondary companies. Confirm the results match the intended audience
before re-enabling rebuild jobs.

- Recreate development-saved `company_all` filters with `company` (Associated
  company), preserving their recorded fields, values and grouping.
- Earlier development builds used primary-company matching for `company`.
  Recreate those development-saved primary-only filters with `company_primary`
  (Primary company) before rebuilding, to preserve that intent.
- Released installations already use `company` for associated-company matching.
  Keep those released filters as `company`; they require no migration.

### Import event compatibility

The `ImportMappingEvent` company group key remains `mautic.lead.company` for
both contact and company imports, preserving third-party listener compatibility.
