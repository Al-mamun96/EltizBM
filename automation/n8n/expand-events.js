const claim = $input.first().json;
const events = Array.isArray(claim.events) && claim.events.length
  ? claim.events
  : (claim.event && claim.lease_token ? [{event:claim.event,lease_token:claim.lease_token}] : []);
return events.filter(e => e.event && e.lease_token).map(e => ({json:e}));
