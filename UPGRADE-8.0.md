# Upgrading development installations to Mautic 8.0

## Company segment filters

The development-only `company_all` filter object is removed. If you saved such
filters while testing an earlier 8.x development build, recreate them using the
`company` object (Associated company) before rebuilding the affected segments.
Released installations already use `company`; those stored filters keep their
existing meaning and require no migration. Use `company_primary` only when a
filter should match the primary company exclusively.

The `ImportMappingEvent` company group key remains `mautic.lead.company` for
both contact and company imports, preserving third-party listener compatibility.
