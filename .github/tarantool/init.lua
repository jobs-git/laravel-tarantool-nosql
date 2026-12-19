box.cfg({
    listen = 3301,
    work_dir = '/tmp',
    memtx_memory = 512 * 1024 * 1024,
    memtx_use_mvcc_engine = true,
})

if not box.schema.user.exists('testuser') then
    box.schema.user.create('testuser', { password = 'testpassword' })
end

box.schema.user.grant('testuser', 'super', nil, nil, { if_not_exists = true })

require('log').info('tarantool ready')