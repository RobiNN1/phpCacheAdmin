-- MEMORY USAGE of a batch of keys in one call, -1 for a removed key (a nil would end the reply).

local sizes = {}

for i, key in ipairs(KEYS) do
    sizes[i] = redis.call("MEMORY", "USAGE", key) or -1
end

return sizes
