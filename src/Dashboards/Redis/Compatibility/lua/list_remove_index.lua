-- Remove the item at an index (LREM removes by value): replace it with a unique mark, then remove the mark.
-- ARGV: index, expected SHA1 ("" skips the check), mark. Returns 1 removed, 0 no index, -1 another item.

local value = redis.call("LINDEX", KEYS[1], ARGV[1])

if not value then
    return 0
end

if ARGV[2] ~= "" and redis.sha1hex(value) ~= ARGV[2] then
    return -1
end

redis.call("LSET", KEYS[1], ARGV[1], ARGV[3])

return redis.call("LREM", KEYS[1], 1, ARGV[3])
