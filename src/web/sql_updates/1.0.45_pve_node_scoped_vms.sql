-- Scope pooled-VM identity to (server, vmid) instead of vmid alone, so different
-- Proxmox servers can reuse VMIDs (each host's VMIDs are unique within it, which
-- is Proxmox's own guarantee).  Removes the "distinct VMID range per server"
-- constraint: allocation now carries the server on the assignment.
ALTER TABLE exam_vm_assignments
    ADD COLUMN IF NOT EXISTS pve_node_id INT DEFAULT NULL AFTER vmid;

-- Backfill the server on existing rows from the pool (all currently server 1).
UPDATE exam_vm_assignments a
   JOIN exam_vm_pool p ON a.vmid = p.vmid
    SET a.pve_node_id = p.pve_node_id
  WHERE a.pve_node_id IS NULL AND a.vmid IS NOT NULL;

-- (pve_node_id, vmid) is the new identity of a pooled VM.
ALTER TABLE exam_vm_pool DROP PRIMARY KEY, ADD PRIMARY KEY (pve_node_id, vmid);
