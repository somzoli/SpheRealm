"""Operations the panel can ask for. Every module lists its own in OPS: name => function(**args)."""
from . import certificates, files, logs, processes, services, settings, system

OPS = {}
for module in (system, processes, services, logs, files, certificates, settings):
    OPS.update(module.OPS)
