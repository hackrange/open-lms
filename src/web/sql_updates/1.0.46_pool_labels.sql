-- Labeled pools: a pooled VM carries a label naming what it is (e.g.
-- 'rocky-rhcsa', 'win-2022', 'win11'), so heterogeneous VMs can share one
-- Proxmox resource pool (and broker) while a lesson asks for a specific kind.
-- Allocation filters on this label; the broker gate (resource-pool membership)
-- is unchanged.
ALTER TABLE exam_vm_pool
    ADD COLUMN IF NOT EXISTS label VARCHAR(64) NOT NULL DEFAULT 'rocky-rhcsa' AFTER pve_node_id;

-- Existing VMs are the Rocky RHCSA pool.
UPDATE exam_vm_pool SET label = 'rocky-rhcsa' WHERE label = '' OR label IS NULL;
