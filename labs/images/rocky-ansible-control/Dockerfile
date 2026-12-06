# Ansible control node for the RHCE container labs, FROM rocky-ansible-node.
# Adds ansible-core, the exam collections and git.  The SSH key for the managed
# nodes is made per lab group by the broker; none is in the image.
# Author: Tim Rice
FROM rocky-ansible-node:latest
RUN dnf -y install --setopt=install_weak_deps=False ansible-core git && dnf clean all \
 && su - student -c "ansible-galaxy collection install ansible.posix community.general >/dev/null 2>&1" || true \
 && printf 'Ansible control node. Try: ansible all -m ping\n' > /etc/motd
